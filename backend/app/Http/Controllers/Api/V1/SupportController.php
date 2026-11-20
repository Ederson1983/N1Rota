<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Support\Models\SupportAttachment;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Support\SupportDesk;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as HttpStatus;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Ajuda e suporte do titular: protocolos, mensagens, encerramento e pedido de contato. O andamento
 * da equipe chega da Nissitech Central e aparece no mesmo protocolo. Disponível também com a
 * assinatura em leitura (o titular sempre consegue pedir ajuda).
 */
final class SupportController extends Controller
{
    public function __construct(private readonly SupportDesk $desk) {}

    public function index(): JsonResponse
    {
        $tickets = SupportTicket::query()->orderByDesc('created_at')->limit(100)->get();

        return response()->json(['data' => $tickets->map(fn (SupportTicket $t) => $this->summary($t))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', 'in:bug,question,request'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:5000'],
            'origin_reference' => ['nullable', 'string', 'max:300'],
        ]);

        return response()->json(['data' => $this->detail($this->desk->open($request->user(), $data))], HttpStatus::HTTP_CREATED);
    }

    public function contact(Request $request): JsonResponse
    {
        $data = $request->validate([
            'channel' => ['required', 'in:email,phone,whatsapp'],
            'value' => ['required', 'string', 'max:254'],
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json(['data' => $this->detail($this->desk->requestContact($request->user(), $data['channel'], $data['value'], $data['subject'], $data['message']))], HttpStatus::HTTP_CREATED);
    }

    public function show(SupportTicket $ticket): JsonResponse
    {
        return response()->json(['data' => $this->detail($ticket)]);
    }

    public function reply(Request $request, SupportTicket $ticket): JsonResponse
    {
        $data = $request->validate(['message' => ['required', 'string', 'max:5000']]);
        $this->desk->reply($request->user(), $ticket, $data['message']);

        return response()->json(['data' => $this->detail($ticket->refresh())], HttpStatus::HTTP_CREATED);
    }

    /**
     * Download do anexo de uma resposta da equipe: só do próprio titular (RLS + protocolo), só depois
     * de buscado e validado. O titular nunca é levado à Central.
     */
    public function attachment(SupportTicket $ticket, string $attachment): Response
    {
        $a = Str::isUuid($attachment) ? SupportAttachment::query()->where('ticket_id', $ticket->getKey())->where('id', $attachment)->where('status', 'available')->first() : null;
        if ($a === null || ! Storage::disk('local')->exists((string) $a->storage_path)) {
            throw new NotFoundHttpException;
        }

        return response((string) Storage::disk('local')->get((string) $a->storage_path), 200, [
            'Content-Type' => $a->content_type, 'Content-Length' => (string) $a->size_bytes,
            'Content-Disposition' => 'attachment; filename="'.addcslashes($a->name, '"\\').'"; filename*=UTF-8\'\''.rawurlencode($a->name),
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function close(SupportTicket $ticket): JsonResponse
    {
        return response()->json(['data' => $this->detail($this->desk->close($ticket))]);
    }

    /** @return array<string, mixed> */
    private function summary(SupportTicket $t): array
    {
        return ['id' => $t->id, 'protocol' => $t->protocol, 'kind' => $t->kind, 'subject' => $t->subject, 'status' => $t->status,
            'team_status' => $t->central_status, 'created_at' => $t->created_at?->toIso8601String(), 'updated_at' => $t->updated_at?->toIso8601String()];
    }

    /** @return array<string, mixed> */
    private function detail(SupportTicket $t): array
    {
        $attachments = SupportAttachment::query()->where('ticket_id', $t->getKey())->orderBy('created_at')->orderBy('id')->get()->groupBy('message_id');

        return $this->summary($t) + [
            'contact_preference' => $t->contact_preference,
            'messages' => $t->messages()->get()->map(fn ($m) => ['id' => $m->id, 'author' => $m->author, 'author_name' => $m->author === 'team' ? $m->author_name : null,
                'body' => $m->body, 'created_at' => $m->created_at->toIso8601String(),
                'attachments' => ($attachments[$m->id] ?? collect())->map(fn ($a) => ['id' => $a->id, 'name' => $a->name, 'content_type' => $a->content_type, 'size' => $a->size_bytes,
                    'status' => $a->status === 'available' ? 'available' : ($a->status === 'pending' ? 'processing' : 'unavailable')])->values()->all()])->all(),
        ];
    }
}
