<?php

namespace App\Domain\Sales;

use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Jobs\DispatchConversion;
use App\Domain\Sales\Models\CheckoutIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Registro central dos eventos do funil (sales.funnel_events). O id do
 * evento é o Event ID compartilhado com o navegador e com as plataformas de
 * anúncio, para deduplicação. Eventos únicos (Lead, Purchase, ativação) são
 * garantidos por índices: repetir a gravação não duplica nem reenvia.
 */
final class FunnelRecorder
{
    public function __construct(private readonly ConversionPlatforms $platforms) {}

    /**
     * Grava o evento e, para conversões de anúncio, agenda o envio pelo
     * servidor. Devolve o id do evento, ou null quando ele já existia.
     */
    public function record(
        FunnelEvent $event,
        ?CheckoutIntent $intent = null,
        ?string $subscriptionId = null,
        ?string $value = null,
        ?string $currency = null,
        bool $isSimulated = false,
        ?string $eventId = null,
        string $source = 'server',
        ?string $path = null,
        array $utm = [],
    ): ?string {
        $eventId ??= (string) Str::uuid7();
        $attribution = $intent?->attribution ?? $utm;

        $inserted = DB::selectOne(
            'insert into sales.funnel_events
                (id, event_name, intent_id, subscription_id, source, path, utm_source, utm_medium, utm_campaign, value, currency, is_simulated, occurred_at)
             values (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, now())
             on conflict do nothing
             returning id',
            [
                $eventId,
                $event->value,
                $intent?->getKey(),
                $subscriptionId,
                $source,
                $path,
                $attribution['utm_source'] ?? null,
                $attribution['utm_medium'] ?? null,
                $attribution['utm_campaign'] ?? null,
                $value,
                $currency,
                $isSimulated,
            ],
        );

        if ($inserted === null) {
            return null;
        }

        if ($source === 'server' && $intent !== null) {
            $this->scheduleConversions($event, $eventId, $intent);
        }

        return $eventId;
    }

    /**
     * Uma linha por plataforma, sempre: o painel mostra por que uma conversão
     * não saiu (sem consentimento, plataforma desligada). Só "pending" vai à fila.
     */
    private function scheduleConversions(FunnelEvent $event, string $eventId, CheckoutIntent $intent): void
    {
        foreach ($this->platforms->for($event) as $platform => $adapter) {
            $status = match (true) {
                ! $intent->hasAdvertisingConsent() => 'no_consent',
                ! $adapter->isEnabled() => 'disabled',
                default => 'pending',
            };

            $id = (string) Str::uuid7();
            $created = DB::selectOne(
                'insert into sales.conversion_dispatches (id, funnel_event_id, platform, status, created_at, updated_at)
                 values (?, ?, ?, ?, now(), now())
                 on conflict (funnel_event_id, platform) do nothing
                 returning id',
                [$id, $eventId, $platform, $status],
            );

            if ($created !== null && $status === 'pending') {
                DispatchConversion::dispatch($id)->afterCommit();
            }
        }
    }
}
