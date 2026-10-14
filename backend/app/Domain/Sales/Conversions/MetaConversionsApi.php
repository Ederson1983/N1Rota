<?php

namespace App\Domain\Sales\Conversions;

use Illuminate\Support\Facades\Http;

/**
 * Meta Conversions API (servidor). Desligada até existirem Pixel ID e token
 * de acesso no ambiente (N1ROTA_META_PIXEL_ID, N1ROTA_META_CAPI_TOKEN) e
 * N1ROTA_META_CAPI_ENABLED=true. O token nunca vai para o navegador.
 * O event_id é o mesmo do Pixel, para a Meta deduplicar navegador/servidor.
 */
final class MetaConversionsApi implements ConversionAdapter
{
    public function isEnabled(): bool
    {
        $config = config('n1rota.marketing.meta');

        return ($config['capi_enabled'] ?? false) === true
            && ($config['pixel_id'] ?? '') !== ''
            && ($config['capi_token'] ?? '') !== '';
    }

    public function send(Conversion $conversion): void
    {
        $config = config('n1rota.marketing.meta');
        $name = $conversion->event->metaName() ?? throw new ConversionRejected('Evento sem correspondente na Meta.');

        $userData = array_filter([
            'em' => $conversion->hashedEmail() === null ? null : [$conversion->hashedEmail()],
            'fbc' => $conversion->fbc(),
        ]);

        $event = array_filter([
            'event_name' => $name,
            'event_time' => $conversion->occurredAt->getTimestamp(),
            'event_id' => $conversion->eventId,
            'action_source' => 'website',
            'event_source_url' => $conversion->sourceUrl,
            'user_data' => $userData,
            'custom_data' => $conversion->value === null ? null : [
                'value' => (float) $conversion->value,
                'currency' => $conversion->currency,
            ],
        ], fn ($value) => $value !== null);

        $body = array_filter([
            'data' => [$event],
            'test_event_code' => ($config['test_event_code'] ?? '') !== '' ? $config['test_event_code'] : null,
        ]);

        $response = Http::timeout(10)
            ->withToken((string) $config['capi_token'])
            ->post(sprintf('https://graph.facebook.com/%s/%s/events', $config['graph_version'], $config['pixel_id']), $body);

        if (! $response->successful()) {
            throw new ConversionRejected('Meta respondeu HTTP '.$response->status());
        }
    }
}
