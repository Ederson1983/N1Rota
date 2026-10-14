<?php

namespace App\Domain\Sales\Conversions;

use Illuminate\Support\Facades\Http;

/**
 * Google Ads — upload de conversões de compra confirmadas pelo servidor
 * (ConversionUploadService.UploadClickConversions). Exige credenciais da
 * Google Ads API (developer token, ID do cliente, ação de conversão e um
 * access token OAuth obtido pela operação); sem todas elas, fica desligado.
 * O order_id é o Event ID: o Google descarta reenvios do mesmo pedido.
 * Sem gclid/gbraid/wbraid (clique não atribuído ou sem consentimento) não há envio.
 */
final class GoogleAdsConversions implements ConversionAdapter
{
    public function isEnabled(): bool
    {
        $config = config('n1rota.marketing.google');

        return ($config['server_upload_enabled'] ?? false) === true
            && ($config['developer_token'] ?? '') !== ''
            && ($config['customer_id'] ?? '') !== ''
            && ($config['purchase_conversion_action'] ?? '') !== ''
            && ($config['access_token'] ?? '') !== '';
    }

    public function send(Conversion $conversion): void
    {
        $config = config('n1rota.marketing.google');
        $clickId = array_filter(['gclid' => $conversion->gclid, 'gbraid' => $conversion->gbraid, 'wbraid' => $conversion->wbraid]);

        if ($clickId === []) {
            throw new ConversionRejected('Sem identificador de clique do Google para esta conversão.');
        }

        $body = [
            'conversions' => [array_filter([
                ...$clickId,
                'conversionAction' => sprintf('customers/%s/conversionActions/%s', $config['customer_id'], $config['purchase_conversion_action']),
                'conversionDateTime' => $conversion->occurredAt->format('Y-m-d H:i:sP'),
                'conversionValue' => $conversion->value === null ? null : (float) $conversion->value,
                'currencyCode' => $conversion->currency,
                'orderId' => $conversion->eventId,
            ], fn ($value) => $value !== null)],
            'partialFailure' => true,
        ];

        $response = Http::timeout(10)
            ->withToken((string) $config['access_token'])
            ->withHeaders(['developer-token' => (string) $config['developer_token']])
            ->post(sprintf('https://googleads.googleapis.com/%s/customers/%s:uploadClickConversions', $config['api_version'], $config['customer_id']), $body);

        if (! $response->successful() || $response->json('partialFailureError') !== null) {
            throw new ConversionRejected('Google Ads respondeu HTTP '.$response->status());
        }
    }
}
