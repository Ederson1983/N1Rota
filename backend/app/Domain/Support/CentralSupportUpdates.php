<?php

namespace App\Domain\Support;

use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Illuminate\Support\defer;

/**
 * Retorno do atendimento enviado pela Nissitech Central ao protocolo do titular. Autenticado pela
 * mesma credencial da integração (HMAC sobre "timestamp.corpo", janela de 5 min), deduplicado por
 * update_id (mesmo id e mesmo corpo → já aplicado; corpo diferente → 409). O tenant é descoberto
 * pelo protocolo (função SECURITY DEFINER) e a gravação roda sob o RLS dele. O andamento só avança
 * com versão maior (retorno atrasado não regride).
 *
 * Confirmação (contrato 2026-11-v2): a resposta ecoa update_id, protocolo e, em mensagem, o id da
 * mensagem — a Central só considera aplicada a confirmação que corresponde ao que enviou. O registro
 * em central_updates é gravado NA MESMA transação da aplicação; por isso "duplicate" informa o
 * resultado original (original_status: applied | stale), que a Central usa como prova.
 */
final class CentralSupportUpdates
{
    public function __construct(private readonly TenantTransaction $tenantTransaction) {}

    /**
     * @param  array<string, string>  $headers  em minúsculas
     * @return array{status: string, update_id: string, protocol: string, message_id?: string, original_status?: string}
     */
    public function receive(string $rawBody, array $headers): array
    {
        $this->authenticate($rawBody, $headers);
        $p = json_decode($rawBody, true);
        if (! is_array($p) || ! is_string($p['update_id'] ?? null) || ! is_string($p['protocol'] ?? null) || ! in_array($p['type'] ?? null, ['message', 'status'], true)
            || ! is_int($p['version'] ?? null) || ! in_array($p['status'] ?? null, ['open', 'in_progress', 'waiting_customer', 'resolved', 'closed'], true)
            || ($p['type'] === 'message' && (! is_string($p['message']['id'] ?? null) || ! is_string($p['message']['body'] ?? null) || mb_strlen($p['message']['body']) > 5000))) {
            throw new HttpException(422, 'Atualização da Central fora do contrato.');
        }
        $hash = hash('sha256', $rawBody);
        $previous = DB::table('support.central_updates')->where('update_id', $p['update_id'])->first();
        if ($previous !== null) {
            if (trim((string) $previous->payload_hash) !== $hash) {
                throw new HttpException(409, 'Este update_id já foi recebido com outro conteúdo.');
            }

            return self::ack($p, 'duplicate') + ['original_status' => (string) $previous->outcome];
        }
        $tenantId = DB::scalar('select support.tenant_for_protocol(?)', [$p['protocol']]);
        if ($tenantId === null) {
            throw new HttpException(404, 'Protocolo desconhecido.');
        }

        try {
            return $this->tenantTransaction->run((string) $tenantId, function () use ($p, $hash) {
                $ticket = SupportTicket::withoutGlobalScope(TenantScope::class)->where('protocol', $p['protocol'])->lockForUpdate()->firstOrFail();
                $outcome = 'applied';
                if ($p['type'] === 'message' && ! SupportMessage::withoutGlobalScope(TenantScope::class)->where('central_message_id', $p['message']['id'])->exists()) {
                    $message = new SupportMessage(['author' => 'team', 'author_name' => mb_substr((string) ($p['message']['author_name'] ?? 'Equipe Nissitech'), 0, 80), 'body' => $p['message']['body']]);
                    $message->tenant_id = $ticket->tenant_id;
                    $message->ticket_id = $ticket->getKey();
                    $message->central_message_id = $p['message']['id'];
                    $message->save();
                }
                // Anexos da resposta (referência protegida): registrados como pendentes; a busca
                // servidor a servidor acontece depois da resposta (a mensagem não depende dela).
                if ($p['type'] === 'message' && is_array($p['message']['attachments'] ?? null) && $p['message']['attachments'] !== []) {
                    $messageId = SupportMessage::withoutGlobalScope(TenantScope::class)->where('central_message_id', $p['message']['id'])->value('id');
                    if ($messageId !== null) {
                        app(CentralAttachments::class)->record((string) $ticket->tenant_id, (string) $ticket->getKey(), (string) $messageId, $p['message']['attachments']);
                        defer(fn () => app(CentralAttachments::class)->fetchDue(10));
                    }
                }
                if ($p['version'] > $ticket->central_version) {
                    $ticket->central_status = $p['status'];
                    $ticket->central_version = $p['version'];
                    $ticket->save();
                } elseif ($p['type'] === 'status') {
                    $outcome = 'stale';
                }
                DB::table('support.central_updates')->insert(['update_id' => $p['update_id'], 'payload_hash' => $hash, 'protocol' => $p['protocol'], 'outcome' => $outcome, 'received_at' => CarbonImmutable::now('UTC')]);

                return self::ack($p, $outcome);
            });
        } catch (UniqueConstraintViolationException) {
            // Entrega concorrente do mesmo update_id: a outra transação aplicou e registrou.
            $winner = DB::table('support.central_updates')->where('update_id', $p['update_id'])->value('outcome');

            return self::ack($p, 'duplicate') + ($winner === null ? [] : ['original_status' => (string) $winner]);
        }
    }

    /**
     * @param  array<string, mixed>  $p
     * @return array{status: string, update_id: string, protocol: string, message_id?: string}
     */
    private static function ack(array $p, string $status): array
    {
        return ['status' => $status, 'update_id' => (string) $p['update_id'], 'protocol' => (string) $p['protocol']]
            + ($p['type'] === 'message' ? ['message_id' => (string) $p['message']['id']] : []);
    }

    /** @param array<string, string> $headers */
    private function authenticate(string $rawBody, array $headers): void
    {
        $secret = (string) config('n1rota.central.secret');
        $keyId = (string) config('n1rota.central.key_id');
        $ts = (string) ($headers['x-nissitech-timestamp'] ?? '');
        $valid = $secret !== '' && $keyId !== '' && hash_equals($keyId, (string) ($headers['x-nissitech-key-id'] ?? ''))
            && preg_match('/^\d{9,12}$/', $ts) === 1 && abs(CarbonImmutable::now('UTC')->getTimestamp() - (int) $ts) <= (int) config('n1rota.central.window_seconds', 300)
            && hash_equals('sha256='.hash_hmac('sha256', $ts.'.'.$rawBody, $secret), (string) ($headers['x-nissitech-signature'] ?? ''));
        if (! $valid) {
            throw new HttpException(401, 'Credencial ou assinatura inválida.');
        }
    }
}
