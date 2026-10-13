<?php

namespace App\Domain\Billing\Gateway;

use InvalidArgumentException;

/**
 * Provedores de pagamento disponíveis neste ambiente, declarados em
 * config('n1rota.billing.providers'). Nenhum provedor real está integrado:
 * para incluir Asaas, Mercado Pago ou Efí, basta uma classe que implemente
 * PaymentGateway e uma entrada nesse mapa, com credenciais no ambiente.
 * Sem provedor configurado, a contratação fica indisponível e os webhooks
 * são recusados.
 */
final class GatewayRegistry
{
    /** Provedor usado em novas contratações (N1ROTA_BILLING_GATEWAY). */
    public function current(): ?PaymentGateway
    {
        $name = config('n1rota.billing.gateway');

        return is_string($name) && $name !== '' ? $this->forProvider($name) : null;
    }

    /**
     * Provedor de um webhook. Só o provedor ativo é aceito: um provedor
     * desligado não pode alterar assinaturas.
     */
    public function forProvider(string $name): ?PaymentGateway
    {
        if ($name !== config('n1rota.billing.gateway')) {
            return null;
        }

        /** @var array<string, array{class: class-string<PaymentGateway>, environments?: list<string>}> $providers */
        $providers = config('n1rota.billing.providers', []);
        $definition = $providers[$name] ?? null;

        if ($definition === null) {
            return null;
        }

        if (isset($definition['environments']) && ! app()->environment($definition['environments'])) {
            return null;
        }

        $gateway = app($definition['class']);

        if (! $gateway instanceof PaymentGateway || $gateway->name() !== $name) {
            throw new InvalidArgumentException("Provedor de pagamento [{$name}] mal configurado.");
        }

        return $gateway;
    }
}
