<?php

namespace App\Domain\Support;

use App\Domain\Central\CentralOutbox;
use App\Domain\Identity\Models\User;
use App\Domain\Support\Models\SupportMessage;
use App\Domain\Support\Models\SupportTicket;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Suporte do titular no próprio N1Rota. Cada ação grava o protocolo/mensagem E o evento da outbox da
 * Central na mesma transação; o atendimento da equipe acontece na Central (fila única) e volta ao
 * mesmo protocolo pelo retorno assinado (CentralSupportUpdates). Indisponibilidade da Central não
 * impede abrir, responder ou encerrar: o envio fica pendente na outbox.
 */
final class SupportDesk
{
    public function __construct(private readonly CentralOutbox $outbox) {}

    /** @param array{kind: string, subject: string, message: string, origin_reference?: string|null} $data */
    public function open(User $user, array $data): SupportTicket
    {
        return DB::transaction(function () use ($user, $data) {
            $ticket = new SupportTicket([
                'kind' => $data['kind'], 'subject' => trim($data['subject']), 'product_version' => self::version(),
                'origin_reference' => isset($data['origin_reference']) ? mb_substr((string) $data['origin_reference'], 0, 300) : null,
            ]);
            $ticket->protocol = self::protocol();
            $ticket->created_by = $user->getKey();
            $ticket->save();
            $message = $this->customerMessage($ticket, $user, $data['message']);
            $this->outbox->record('support.created', 'support', $ticket->protocol, [
                'protocol' => $ticket->protocol, 'kind' => $ticket->kind, 'subject' => $ticket->subject, 'customer' => self::customer($ticket, $user),
                'product_version' => $ticket->product_version, 'origin_reference' => $ticket->origin_reference, 'message' => self::messagePayload($message),
            ]);

            return $ticket;
        });
    }

    /** Pedido de contato: entra na mesma fila de atendimento da equipe (protocolo kind = contact). */
    public function requestContact(User $user, string $channel, string $value, string $subject, string $message): SupportTicket
    {
        return DB::transaction(function () use ($user, $channel, $value, $subject, $message) {
            $ticket = new SupportTicket(['kind' => 'contact', 'subject' => trim($subject), 'product_version' => self::version(), 'contact_preference' => ['channel' => $channel, 'value' => trim($value)]]);
            $ticket->protocol = self::protocol();
            $ticket->created_by = $user->getKey();
            $ticket->save();
            $this->customerMessage($ticket, $user, $message);
            $this->outbox->record('contact.requested', 'contact_request', $ticket->protocol, [
                'request_id' => $ticket->protocol, 'customer' => self::customer($ticket, $user), 'channel' => $channel, 'value' => trim($value),
                'subject' => $ticket->subject, 'message' => trim($message),
            ]);

            return $ticket;
        });
    }

    public function reply(User $user, SupportTicket $ticket, string $body): SupportMessage
    {
        return DB::transaction(function () use ($user, $ticket, $body) {
            $locked = SupportTicket::query()->whereKey($ticket->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === 'closed') {
                throw ValidationException::withMessages(['body' => 'Este protocolo foi encerrado. Abra um novo, se precisar.']);
            }
            $message = $this->customerMessage($locked, $user, $body);
            $this->outbox->record('support.message_added', 'support', $locked->protocol, ['protocol' => $locked->protocol, 'message' => self::messagePayload($message)]);

            return $message;
        });
    }

    public function close(SupportTicket $ticket): SupportTicket
    {
        return DB::transaction(function () use ($ticket) {
            $locked = SupportTicket::query()->whereKey($ticket->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->status === 'closed') {
                return $locked;
            }
            $locked->status = 'closed';
            $locked->closed_at = CarbonImmutable::now();
            $locked->save();
            $this->outbox->record('support.status_changed', 'support', $locked->protocol, ['protocol' => $locked->protocol, 'status' => 'closed']);

            return $locked;
        });
    }

    private function customerMessage(SupportTicket $ticket, User $user, string $body): SupportMessage
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 5000) {
            throw ValidationException::withMessages(['message' => 'Escreva a mensagem (até 5.000 caracteres).']);
        }
        $message = new SupportMessage(['author' => 'customer', 'body' => $body]);
        $message->ticket_id = $ticket->getKey();
        $message->created_by = $user->getKey();
        $message->save();

        return $message;
    }

    /** @return array<string, string> */
    private static function messagePayload(SupportMessage $m): array
    {
        return ['id' => (string) $m->getKey(), 'author' => 'customer', 'body' => $m->body, 'sent_at' => CarbonImmutable::parse($m->created_at)->utc()->format('Y-m-d\TH:i:s\Z')];
    }

    /** @return array{id: string, name: string, email: string} */
    private static function customer(SupportTicket $ticket, User $user): array
    {
        $tenant = DB::table('core.tenants')->where('id', $ticket->tenant_id)->value('display_name');

        return ['id' => (string) $ticket->tenant_id, 'name' => (string) ($tenant ?? $user->name), 'email' => (string) $user->email];
    }

    private static function protocol(): string
    {
        return 'N1R-'.CarbonImmutable::now('America/Sao_Paulo')->format('ymd').'-'.Str::upper(Str::random(6));
    }

    private static function version(): ?string
    {
        $version = (string) config('app.version', '');

        return $version === '' ? null : mb_substr($version, 0, 64);
    }
}
