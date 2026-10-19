<?php

namespace App\Domain\Billing\Gateway;

use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use InvalidArgumentException;

/**
 * Provedores de pagamento disponíveis neste ambiente, declarados em
 * config('n1rota.billing.providers'). Contratação real depende também da
 * autorização explícita billing.charges_enabled, separada do controle de acesso.
 * Sem provedor comercial configurado, a contratação fica indisponível.
 * Webhooks Asaas são resolvidos separadamente e exigem autenticação do token.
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
     * Provedor das operações comerciais: só o selecionado é disponibilizado.
     * O cliente HTTP ainda bloqueia mutações que podem gerar cobranças reais.
     */
    public function forProvider(string $name): ?PaymentGateway
    {
        if ($name !== config('n1rota.billing.gateway')) {
            return null;
        }

        return $this->resolve($name);
    }

    /** Recepção Asaas independe da venda; o token é validado antes de processar qualquer evento. */
    public function forWebhook(string $name): ?PaymentGateway
    {
        return $name === AsaasGateway::NAME ? $this->resolve($name) : $this->forProvider($name);
    }

    private function resolve(string $name): ?PaymentGateway
    {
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
