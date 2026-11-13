<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Suporte no painel Nissitech: SOMENTE LEITURA. O atendimento da equipe (responder, atribuir, mudar
 * o andamento) acontece na Nissitech Central, em fila única; aqui a equipe consulta o protocolo
 * original e navega até a Central ("Atender na Central"), evitando duas filas editáveis divergentes.
 */
final class AdminSupportController extends Controller
{
    private const PER_PAGE = 20;

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['nullable', 'in:open,closed'], 'page' => ['nullable', 'integer', 'min:1']]);
        $page = (int) ($filters['page'] ?? 1);
        $rows = DB::select('select * from admin.support_tickets(?, ?, ?, null)', [$filters['status'] ?? null, self::PER_PAGE, ($page - 1) * self::PER_PAGE]);

        return response()->json([
            'data' => array_map(fn (object $r) => $this->present($r), $rows),
            'meta' => ['current_page' => $page, 'last_page' => max(1, (int) ceil(((int) ($rows[0]->total ?? 0)) / self::PER_PAGE)), 'total' => (int) ($rows[0]->total ?? 0)],
        ]);
    }

    public function show(string $protocol): JsonResponse
    {
        if (preg_match('/^N1R-\d{6}-[A-Z0-9]{6}$/', $protocol) !== 1) {
            throw new NotFoundHttpException;
        }
        $ticket = DB::selectOne('select * from admin.support_tickets(null, 1, 0, ?)', [$protocol]);
        if ($ticket === null) {
            throw new NotFoundHttpException;
        }

        // No detalhe, "messages" é a conversa (substitui a contagem da listagem).
        return response()->json(['data' => [
            'messages' => array_map(fn (object $m) => ['author' => $m->author, 'author_name' => $m->author_name, 'body' => $m->body, 'created_at' => $m->created_at],
                DB::select('select * from admin.support_ticket_messages(?)', [$protocol])),
        ] + $this->present($ticket)]);
    }

    /** @return array<string, mixed> */
    private function present(object $r): array
    {
        $central = (string) config('n1rota.central.admin_url');

        return [
            'protocol' => $r->protocol, 'kind' => $r->kind, 'subject' => $r->subject, 'status' => $r->status, 'team_status' => $r->central_status,
            'product_version' => $r->product_version, 'origin_reference' => $r->origin_reference, 'account' => $r->account, 'messages' => (int) $r->messages,
            'created_at' => $r->created_at, 'updated_at' => $r->updated_at,
            // Navegação integrada: o atendimento é feito na Central (fila única).
            'central_url' => $central === '' ? null : $central.'/painel/produtos?protocolo='.rawurlencode((string) $r->protocol),
        ];
    }
}
