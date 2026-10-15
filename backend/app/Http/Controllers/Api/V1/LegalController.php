<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Models\User;
use App\Domain\Legal\LegalAcceptances;
use App\Domain\Legal\Models\LegalDocument;
use App\Http\Controllers\Controller;
use App\Support\Pdf\PdfRenderer;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Documentos legais publicados (públicos) e os aceites do titular, com
 * comprovante em PDF.
 */
final class LegalController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => LegalDocument::query()->published()->orderBy('type')->get()
            ->map(fn (LegalDocument $document): array => $this->summary($document))->all()]);
    }

    public function show(string $type): JsonResponse
    {
        if (! array_key_exists($type, LegalDocument::TYPES)) {
            throw new NotFoundHttpException;
        }

        $document = LegalDocument::query()->published()->where('type', $type)->first() ?? throw new NotFoundHttpException;

        return response()->json(['data' => [...$this->summary($document), 'body' => $document->body]]);
    }

    public function acceptances(Request $request, LegalAcceptances $acceptances): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => array_map(fn (object $row): array => [
            'id' => $row->id,
            'type' => $row->type,
            'title' => $row->title,
            'version' => (int) $row->version,
            'context' => $row->context,
            'accepted_at' => CarbonImmutable::parse($row->accepted_at)->toIso8601String(),
            'body_hash' => $row->body_hash,
        ], $acceptances->forUser($user->id))]);
    }

    /** Comprovante dos aceites do titular (versões, datas e hashes). */
    public function receipt(Request $request, LegalAcceptances $acceptances, PdfRenderer $pdf): Response
    {
        /** @var User $user */
        $user = $request->user();
        $timezone = 'America/Sao_Paulo';
        $rows = $acceptances->forUser($user->id);
        if ($rows === []) {
            throw new NotFoundHttpException('Nenhum aceite registrado.');
        }

        return $pdf->download('pdf.legal-receipt', [
            'title' => 'Comprovante de aceite',
            'issuedAt' => now($timezone)->format('d/m/Y \à\s H:i'),
            'name' => $user->name,
            'email' => $user->email,
            'rows' => array_map(fn (object $row): array => [
                'document' => $row->title.' — versão '.$row->version,
                'context' => ['checkout' => 'Contratação', 'signup' => 'Cadastro', 'in_app' => 'No aplicativo'][$row->context] ?? $row->context,
                'accepted_at' => CarbonImmutable::parse($row->accepted_at)->setTimezone($timezone)->format('d/m/Y H:i'),
                'hash' => $row->body_hash,
            ], $rows),
        ], 'n1rota-comprovante-de-aceite.pdf');
    }

    /** @return array<string, mixed> */
    private function summary(LegalDocument $document): array
    {
        return [
            'type' => $document->type,
            'type_label' => $document->typeLabel(),
            'title' => $document->title,
            'version' => $document->version,
            'effective_from' => $document->effective_from?->toDateString(),
            'body_hash' => $document->body_hash,
        ];
    }
}
