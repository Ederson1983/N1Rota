<?php

namespace App\Domain\Billing\Simulation;

use App\Domain\Billing\Enums\BillingInterval;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\ProcessWebhook;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use LogicException;

/**
 * Eventos do provedor SIMULADO (desenvolvimento e testes): monta o webhook,
 * assina com o segredo local e entrega pelo mesmo caminho de um provedor
 * real (autenticação → caixa idempotente → máquina de estados). Nenhum
 * dinheiro é movimentado; assinaturas de provedores reais são recusadas.
 */
final class SimulatedProviderEvents
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly ProcessWebhook $process,
    ) {}

    public function available(): bool
    {
        return $this->gateways->forProvider(SimulatedGateway::NAME) instanceof SimulatedGateway;
    }

    /**
     * @param  array{event_id?: string, payment_reference?: string, failure_reason?: string, occurred_at?: CarbonImmutable}  $options
     * @return string processed, ignored ou duplicate
     */
    public function emit(Subscription $subscription, ProviderEventType $type, array $options = []): string
    {
        $gateway = $this->gateways->forProvider(SimulatedGateway::NAME);

        if (! $gateway instanceof SimulatedGateway || $subscription->provider !== SimulatedGateway::NAME || ! $subscription->is_simulated) {
            throw new LogicException('Eventos simulados só se aplicam a assinaturas do provedor simulado em desenvolvimento e testes.');
        }

        $now = $options['occurred_at'] ?? now()->toImmutable();
        $payload = [
            'id' => $options['event_id'] ?? 'sim_evt_'.Str::lower((string) Str::ulid()),
            'type' => $type->value,
            'subscription_ref' => $subscription->provider_subscription_ref,
            'occurred_at' => $now->toIso8601String(),
        ];

        if ($type->paymentStatus() !== null) {
            $payload['payment'] = [
                'reference' => $options['payment_reference'] ?? 'sim_pay_'.Str::lower((string) Str::ulid()),
                'amount' => (string) ($subscription->price_amount ?? $subscription->plan->price_amount),
                'currency' => $subscription->currency ?? $subscription->plan->currency,
                'failure_reason' => $type === ProviderEventType::PaymentFailed ? ($options['failure_reason'] ?? 'Recusa simulada') : null,
            ];
        }

        if ($type === ProviderEventType::PaymentSucceeded) {
            // Renovação começa no fim da vigência atual (se ainda não venceu).
            $start = $subscription->current_period_end !== null && $subscription->current_period_end->greaterThan($now)
                ? $subscription->current_period_end
                : $now;
            $yearly = ($subscription->billing_interval ?? $subscription->plan->billing_interval->value) === BillingInterval::Year->value;
            $payload['period'] = [
                'start' => $start->toIso8601String(),
                'end' => ($yearly ? $start->addYear() : $start->addMonth())->toIso8601String(),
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
