<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Support\Models\SupportTicket;
use App\Domain\Support\SupportDesk;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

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
        return $this->summary($t) + [
            'contact_preference' => $t->contact_preference,
            'messages' => $t->messages()->get()->map(fn ($m) => ['id' => $m->id, 'author' => $m->author, 'author_name' => $m->author === 'team' ? $m->author_name : null,
                'body' => $m->body, 'created_at' => $m->created_at->toIso8601String()])->all(),
        ];
    }
}
