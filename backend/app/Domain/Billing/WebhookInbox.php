<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Gateway\WebhookEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Caixa de entrada idempotente de webhooks (billing.payment_events).
 *
 * O par (provider, external_event_id) é único: reentregas do mesmo evento
 * não são reprocessadas depois de concluídas. Eventos que falharam ficam
 * disponíveis para a próxima reentrega do provedor. O runtime não lê o
 * payload bruto (privilégio por coluna), apenas o grava.
 */
final class WebhookInbox
{
    public const RECEIVED = 'received';

    public const PROCESSED = 'processed';

    public const IGNORED = 'ignored';

    public const FAILED = 'failed';

    /** @return string|null id do evento a processar; null quando já concluído antes */
    public function record(string $provider, WebhookEvent $event): ?string
    {
        $inserted = DB::selectOne(
            'insert into billing.payment_events (id, provider, external_event_id, event_type, payload)
             values (?, ?, ?, ?, ?::jsonb)
             on conflict (provider, external_event_id) do nothing
             returning id',
            [(string) Str::uuid7(), $provider, $event->externalEventId, $event->type->value, json_encode($event->payload, JSON_THROW_ON_ERROR)],
        );

        if ($inserted !== null) {
            return $inserted->id;
        }

        $existing = $this->find($provider, $event->externalEventId);

        return $existing !== null && ! $this->isConcluded($existing->processing_status) ? $existing->id : null;
    }

    /**
     * Bloqueia o evento até o fim da transação: entregas simultâneas do mesmo
     * evento esperam e, ao obter o bloqueio, encontram-no concluído.
     */
    public function claim(string $id): bool
    {
        $status = DB::scalar('select processing_status from billing.payment_events where id = ? for update', [$id]);

        return $status !== null && ! $this->isConcluded($status);
    }

    public function mark(string $id, string $status, ?string $note = null, ?string $subscriptionId = null): void
    {
        DB::update(
            'update billing.payment_events set processing_status = ?, processing_note = ?, subscription_id = coalesce(?, subscription_id), processed_at = now() where id = ?',
            [$status, $note === null ? null : Str::limit($note, 250), $subscriptionId, $id],
        );
    }

    private function find(string $provider, string $externalEventId): ?object
    {
        return DB::selectOne(
            'select id, processing_status from billing.payment_events where provider = ? and external_event_id = ?',
            [$provider, $externalEventId],
        );
    }

    private function isConcluded(string $status): bool
    {
        return in_array($status, [self::PROCESSED, self::IGNORED], true);
    }
}
