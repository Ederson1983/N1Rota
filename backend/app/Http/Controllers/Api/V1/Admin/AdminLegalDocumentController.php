<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Legal\Models\LegalDocument;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Contratos e termos: versões, aprovação e publicação.
 *
 * - Toda versão nasce rascunho; só rascunho é editado.
 * - Aprovar exige confirmar a revisão (o texto congela, com hash).
 * - Só documento aprovado é publicado; a versão publicada anterior do mesmo
 *   tipo é retirada na mesma transação. Nada retroage: aceites antigos
 *   continuam ligados à versão e ao hash que foram aceitos.
 * - O sistema não redige texto jurídico: o conteúdo vem de quem opera.
 */
final class AdminLegalDocumentController extends Controller
{
    use AdminRequests;

    public function index(): JsonResponse
    {
        $acceptances = collect(DB::select('select document_id, count(*) as total from legal.acceptances group by document_id'))->keyBy('document_id');

        $documents = LegalDocument::query()->orderBy('type')->orderByDesc('version')->get()
            ->map(fn (LegalDocument $document): array => [
                ...$this->summary($document),
                'acceptances' => (int) ($acceptances[$document->id]->total ?? 0),
            ]);

        return response()->json(['data' => [
            'types' => collect(LegalDocument::TYPES)->map(fn (string $label, string $type): array => [
                'type' => $type,
                'label' => $label,
                'published' => $documents->first(fn (array $doc): bool => $doc['type'] === $type && $doc['status'] === 'published'),
            ])->values()->all(),
            'documents' => $documents->all(),
        ]]);
    }

    public function show(LegalDocument $document): JsonResponse
    {
        return response()->json(['data' => [...$this->summary($document), 'body' => $document->body]]);
    }

    public function store(Request $request, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageLegalDocuments);
        $data = $this->validated($request, withType: true);

        $document = DB::transaction(function () use ($data, $admin): LegalDocument {
            // Numeração sequencial por tipo, sem corrida entre duas criações simultâneas.
            DB::statement('select pg_advisory_xact_lock(hashtext(?))', ['legal.documents:'.$data['type']]);
            $version = (int) LegalDocument::query()->where('type', $data['type'])->max('version') + 1;
            $document = new LegalDocument([...$data, 'version' => $version]);
            $document->body_hash = LegalDocument::hashBody($data['body']);
            $document->status = 'draft';
            $document->created_by = $admin->getKey();
            $document->save();

            return $document;
        });
        $audit->record($admin, 'admin.legal_draft_created', 'legal_document', $document->id, ['type' => $document->type, 'version' => $document->version]);

        return response()->json(['data' => [...$this->summary($document->refresh()), 'body' => $document->body]], 201);
    }

    public function update(Request $request, LegalDocument $document, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageLegalDocuments);
        $this->requireStatus($document, 'draft', 'Só rascunhos podem ser editados. Crie uma nova versão.');
        $data = $this->validated($request, withType: false);

        $document->fill($data);
        $document->body_hash = LegalDocument::hashBody($data['body']);
        $document->save();
        $audit->record($admin, 'admin.legal_draft_updated', 'legal_document', $document->id, ['version' => $document->version]);

        return response()->json(['data' => [...$this->summary($document), 'body' => $document->body]]);
    }

    public function approve(Request $request, LegalDocument $document, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageLegalDocuments);
        $this->requireStatus($document, 'draft', 'Só rascunhos podem ser aprovados.');
        $data = $request->validate([
            'reviewed' => ['required', 'accepted'],
            'note' => ['nullable', 'string', 'max:255'],
        ], attributes: ['reviewed' => 'confirmação da revisão']);

        $document->status = 'approved';
        $document->approved_by = $admin->getKey();
        $document->approved_at = now()->toImmutable();
        $document->approval_note = $data['note'] ?? null;
        $document->save();
        $audit->record($admin, 'admin.legal_approved', 'legal_document', $document->id, ['version' => $document->version, 'body_hash' => $document->body_hash]);

        return response()->json(['data' => $this->summary($document)]);
    }

    public function publish(Request $request, LegalDocument $document, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageLegalDocuments);
        $this->requireStatus($document, 'approved', 'Só documentos aprovados podem ser publicados.');
        if ($document->effective_from === null || $document->effective_from->isAfter(today())) {
            throw ValidationException::withMessages(['effective_from' => 'A vigência precisa estar definida e começar hoje ou antes para publicar.']);
        }

        DB::transaction(function () use ($document): void {
            LegalDocument::query()->where('type', $document->type)->where('status', 'published')
                ->update(['status' => 'retired', 'retired_at' => now(), 'updated_at' => now()]);
            $document->status = 'published';
            $document->published_at = now()->toImmutable();
            $document->save();
        });
        $audit->record($admin, 'admin.legal_published', 'legal_document', $document->id, ['type' => $document->type, 'version' => $document->version]);

        return response()->json(['data' => $this->summary($document)]);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $withType): array
    {
        return $request->validate([
            ...($withType ? ['type' => ['required', Rule::in(array_keys(LegalDocument::TYPES))]] : []),
            'title' => ['required', 'string', 'min:3', 'max:160'],
            'body' => ['required', 'string', 'min:50', 'max:200000'],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
        ], attributes: ['title' => 'título', 'body' => 'texto', 'effective_from' => 'início da vigência', 'type' => 'tipo']);
    }

    private function requireStatus(LegalDocument $document, string $status, string $message): void
    {
        if ($document->status !== $status) {
            throw new ConflictHttpException($message);
        }
    }

    /** @return array<string, mixed> */
    private function summary(LegalDocument $document): array
    {
        return [
            'id' => $document->id,
            'type' => $document->type,
            'type_label' => $document->typeLabel(),
            'version' => $document->version,
            'title' => $document->title,
            'status' => $document->status,
            'body_hash' => $document->body_hash,
            'effective_from' => $document->effective_from?->toDateString(),
            'approved_at' => $document->approved_at?->toIso8601String(),
            'approval_note' => $document->approval_note,
            'published_at' => $document->published_at?->toIso8601String(),
            'retired_at' => $document->retired_at?->toIso8601String(),
            'created_at' => $document->created_at?->toIso8601String(),
        ];
    }
}
