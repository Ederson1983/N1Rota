<?php

namespace App\Console\Commands;

use App\Domain\Billing\Enums\BillingInterval;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * SOMENTE desenvolvimento/testes: envia ao endpoint de webhooks um evento
 * assinado do provedor simulado para a assinatura em aberto do motorista.
 * Nenhum pagamento real acontece. Valor e vigência vêm do plano contratado.
 */
final class SimulateBillingWebhook extends Command
{
    protected $signature = 'n1rota:billing:simulate
        {email : E-mail do motorista}
        {type : payment_succeeded, payment_failed, payment_refunded, subscription_suspended, subscription_canceled, subscription_expired}';

    protected $description = 'Envia um webhook do provedor SIMULADO (sem pagamento real) para a assinatura do motorista';

    public function handle(GatewayRegistry $gateways, TenantTransaction $tenantTransaction, Kernel $kernel): int
    {
        $gateway = $gateways->forProvider(SimulatedGateway::NAME);
        $type = ProviderEventType::tryFrom((string) $this->argument('type'));

        if (! $gateway instanceof SimulatedGateway || $type === null) {
            $this->error('Provedor simulado indisponível (local/testing com N1ROTA_BILLING_GATEWAY=simulated) ou tipo inválido.');

            return self::FAILURE;
        }

        $user = User::query()->where('email', mb_strtolower((string) $this->argument('email')))->first();
        $tenantId = $user?->activeMemberships()->value('tenant_id');
        $subscription = $tenantId === null ? null : $tenantTransaction->run($tenantId, fn () => Subscription::withoutGlobalScope(TenantScope::class)
            ->with('plan')
            ->where('provider', SimulatedGateway::NAME)
            ->whereNotIn('status', ['canceled', 'expired'])
            ->first());

        if ($subscription === null) {
            $this->error('Nenhuma assinatura simulada em aberto para este e-mail.');

            return self::FAILURE;
        }

        $now = now()->toImmutable();
        $payload = [
            'id' => 'sim_evt_'.Str::lower((string) Str::ulid()),
            'type' => $type->value,
            'subscription_ref' => $subscription->provider_subscription_ref,
            'occurred_at' => $now->toIso8601String(),
        ];

        if ($type->paymentStatus() !== null) {
            $payload['payment'] = [
                'reference' => 'sim_pay_'.Str::lower((string) Str::ulid()),
                'amount' => $subscription->plan->price_amount,
                'currency' => $subscription->plan->currency,
                'failure_reason' => $type === ProviderEventType::PaymentFailed ? 'Recusa simulada' : null,
            ];
        }

        if ($type === ProviderEventType::PaymentSucceeded) {
            $payload['period'] = [
                'start' => $now->toIso8601String(),
                'end' => ($subscription->plan->billing_interval === BillingInterval::Year ? $now->addYear() : $now->addMonth())->toIso8601String(),
            ];
        }

        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $request = Request::create('/api/v1/billing/webhooks/'.SimulatedGateway::NAME, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_'.str_replace('-', '_', strtoupper(SimulatedGateway::SIGNATURE_HEADER)) => $gateway->sign($body),
        ], content: $body);

        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $this->line("[SIMULAÇÃO] {$type->value}: HTTP {$response->getStatusCode()} {$response->getContent()}");

        return $response->isSuccessful() ? self::SUCCESS : self::FAILURE;
    }
}
