<?php

namespace App\Domain\Sales;

use App\Domain\Billing\Enums\BillingInterval;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\ProcessWebhook;
use App\Domain\Sales\Models\CheckoutSession;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * SOMENTE local/testing: faz o papel do provedor de pagamento para uma
 * sessão de checkout simulada. Gera o evento assinado com HMAC e o entrega
 * pelo mesmo caminho dos webhooks reais (autenticação, caixa idempotente,
 * bloqueios). Valor e período vêm do plano no servidor.
 */
final class SimulatedCheckoutProvider
{
    public const OUTCOMES = [
        'approve' => ProviderEventType::PaymentSucceeded,
        'pending' => ProviderEventType::PaymentPending,
        'decline' => ProviderEventType::PaymentFailed,
        'cancel' => ProviderEventType::CheckoutCanceled,
        'expire' => ProviderEventType::CheckoutExpired,
    ];

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly ProcessWebhook $process,
    ) {}

    public function gateway(): ?SimulatedGateway
    {
        $gateway = $this->gateways->forProvider(SimulatedGateway::NAME);

        return $gateway instanceof SimulatedGateway ? $gateway : null;
    }

    /**
     * Entrega o resultado escolhido. Um mesmo id de evento pode ser reenviado
     * (teste de webhook repetido) passando $eventId.
     */
    public function deliver(CheckoutSession $session, string $outcome, ?string $eventId = null): string
    {
        $gateway = $this->gateway() ?? throw new \LogicException('Provedor simulado indisponível neste ambiente.');
        $type = self::OUTCOMES[$outcome] ?? throw new \InvalidArgumentException('Resultado simulado inválido.');
        $intent = $session->intent()->with('plan')->firstOrFail();
        $plan = $intent->plan;
        $now = now()->toImmutable();

        $payload = [
            'id' => $eventId ?? 'sim_evt_'.Str::lower((string) Str::ulid()),
            'type' => $type->value,
            'checkout_ref' => $session->provider_reference,
            'subscription_ref' => (string) $intent->provider_subscription_ref,
            'occurred_at' => $now->toIso8601String(),
        ];

        if ($type->paymentStatus() !== null) {
            $payload['payment'] = [
                // Uma cobrança por sessão: pendente e aprovação posterior atualizam a mesma transação.
                'reference' => 'sim_pay_'.Str::after($session->provider_reference, 'sim_chk_'),
                'amount' => $plan->price_amount,
                'currency' => $plan->currency,
                'failure_reason' => $type === ProviderEventType::PaymentFailed ? 'Recusa simulada' : null,
            ];
        }

        if ($type === ProviderEventType::PaymentSucceeded) {
            $payload['period'] = [
                'start' => $now->toIso8601String(),
                'end' => ($plan->billing_interval === BillingInterval::Year ? $now->addYear() : $now->addMonth())->toIso8601String(),
            ];
        }

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $request = Request::create('/api/v1/billing/webhooks/'.SimulatedGateway::NAME, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.str_replace('-', '_', strtoupper(SimulatedGateway::SIGNATURE_HEADER)) => $gateway->sign($body),
        ], content: $body);

        return $this->process->handle($gateway, $gateway->parseWebhook($request));
    }
}
