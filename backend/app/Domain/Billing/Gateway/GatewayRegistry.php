<?php

namespace App\Domain\Billing\Gateway;

use InvalidArgumentException;

/**
 * Provedores de pagamento disponíveis neste ambiente, declarados em
 * config('n1rota.billing.providers'). Contratação real depende também da
 * autorização explícita billing.charges_enabled, separada do controle de acesso.
 * Sem provedor configurado, a contratação fica indisponível e os webhooks
 * são recusados.
 */
final class GatewayRegistry
{
    /** Provedor usado em novas contratações (N1ROTA_BILLING_GATEWAY). */
    public function current(): ?PaymentGateway
    {
        $name = config('n1rota.billing.gateway');

        $gateway = is_string($name) && $name !== '' ? $this->forProvider($name) : null;

        return $gateway !== null && ! $gateway->isSimulated() && config('n1rota.billing.charges_enabled') !== true
            ? null
            : $gateway;
    }

    /**
     * Provedor de um webhook. Só o provedor ativo é aceito: um provedor
     * desligado não pode alterar assinaturas. A autorização de novas cobranças
     * não impede receber eventos, consultar e cancelar cobranças existentes;
     * o cliente HTTP ainda bloqueia mutações que podem gerar cobranças reais.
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
