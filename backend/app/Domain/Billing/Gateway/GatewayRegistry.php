<?php

namespace App\Domain\Billing\Gateway;

/**
 * Provedores de pagamento disponíveis neste ambiente. Nenhum provedor real
 * está integrado; sem configuração, a contratação fica indisponível e os
 * webhooks são recusados.
 */
final class GatewayRegistry
{
    /** Provedor usado em novas contratações (N1ROTA_BILLING_GATEWAY). */
    public function current(): ?PaymentGateway
    {
        $name = config('n1rota.billing.gateway');

        return is_string($name) ? $this->forProvider($name) : null;
    }

    public function forProvider(string $name): ?PaymentGateway
    {
        if ($name === SimulatedGateway::NAME
            && config('n1rota.billing.gateway') === SimulatedGateway::NAME
            && app()->environment(['local', 'testing'])) {
            return new SimulatedGateway(
                (string) config('n1rota.billing.simulated_webhook_secret'),
                (string) app()->environment(),
            );
        }

        return null;
    }
}
