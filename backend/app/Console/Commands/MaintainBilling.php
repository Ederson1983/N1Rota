<?php

namespace App\Console\Commands;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Billing\SubscriptionMailer;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Manutenção do billing (agendada de hora em hora).
 *
 * Cancelamentos agendados que chegaram à data:
 * - provedor real (Asaas): o acesso já termina na data (SubscriptionAccess);
 *   aqui a assinatura é removida no provedor (nenhuma cobrança futura
 *   sobra) e encerrada no N1Rota, sem depender de um webhook de término;
 * - provedor SIMULADO: este comando faz o papel do provedor e entrega o
 *   evento subscription_canceled pelo caminho normal dos webhooks.
 */
final class MaintainBilling extends Command
{
    protected $signature = 'n1rota:billing:maintain {--recusar-renovacoes : [SIMULAÇÃO] renovações vencidas são recusadas em vez de aprovadas}';

    protected $description = 'Efetiva cancelamentos agendados; no provedor simulado, também renova assinaturas vencidas';

    public function handle(SimulatedProviderEvents $simulated, TenantTransaction $tenantTransaction, GatewayRegistry $gateways, SubscriptionMailer $mailer): int
    {
        $this->finalizeProviderCancellations($tenantTransaction, $gateways, $mailer);

        if (! $simulated->available()) {
            $this->info('Provedor simulado indisponível neste ambiente: cancelamentos são efetivados pelo provedor real.');

            return self::SUCCESS;
        }

        $due = DB::select(<<<'SQL'
            select id, tenant_id from admin.billing_subscriptions()
             where is_simulated and provider = 'simulated' and cancel_at is not null and cancel_at <= ?
               and status not in ('canceled', 'expired')
            SQL, [now()]);

        $applied = 0;
        foreach ($due as $row) {
            $subscription = $tenantTransaction->run($row->tenant_id, fn () => Subscription::withoutGlobalScope(TenantScope::class)
                ->with('plan')->whereKey($row->id)->first());

            if ($subscription !== null && $simulated->emit($subscription, ProviderEventType::SubscriptionCanceled, [
                'event_id' => 'sim_evt_cancel_'.$subscription->id,
            ]) === 'processed') {
                $applied++;
            }
        }

        $this->info("[SIMULAÇÃO] Cancelamentos efetivados: {$applied} de ".count($due).'.');
        $this->renewDue($simulated, $tenantTransaction);

        return self::SUCCESS;
    }

    /** Provedores reais: cancelamentos agendados que chegaram à data. */
    private function finalizeProviderCancellations(TenantTransaction $tenantTransaction, GatewayRegistry $gateways, SubscriptionMailer $mailer): void
    {
        $due = DB::select(<<<'SQL'
            select id, tenant_id, provider from admin.billing_subscriptions()
             where provider <> 'simulated' and cancel_at is not null and cancel_at <= ?
               and status not in ('canceled', 'expired')
            SQL, [now()]);

        $done = 0;
        foreach ($due as $row) {
            $gateway = $gateways->forProvider($row->provider);
            if ($gateway === null) {
                continue;
            }

            try {
                $tenantTransaction->run($row->tenant_id, function () use ($row, $gateway, $mailer): void {
                    $subscription = Subscription::withoutGlobalScope(TenantScope::class)->with('plan')->whereKey($row->id)->lockForUpdate()->first();
                    if ($subscription === null || ! $subscription->status->isOpen()) {
                        return;
                    }

                    $gateway->requestCancellation($subscription, null);
                    $subscription->canceled_at = $subscription->cancel_at;
                    $subscription->transitionTo(SubscriptionStatus::Canceled, EventSource::System, 'cancel_effective');
                    $mailer->send($subscription, SubscriptionUpdateNotification::ENDED, $subscription->cancel_at);
                });
                $done++;
            } catch (Throwable $exception) {
                // Nova tentativa na próxima execução; o acesso já terminou na data.
                report($exception);
            }
        }

        $this->info("Cancelamentos efetivados no provedor: {$done} de ".count($due).'.');
    }

    /**
     * Faz o papel do provedor na cobrança recorrente: assinaturas ativas cujo
     * período venceu, sem cancelamento pedido, recebem a cobrança do novo
     * período (aprovada ou, com --recusar-renovacoes, recusada). Um evento por
     * período: rodar de novo não cobra duas vezes.
     */
    private function renewDue(SimulatedProviderEvents $simulated, TenantTransaction $tenantTransaction): void
    {
        $due = DB::select(<<<'SQL'
            select id, tenant_id, current_period_end from admin.billing_subscriptions()
             where is_simulated and provider = 'simulated' and status = 'active' and cancel_requested_at is null
               and current_period_end is not null and current_period_end <= ?
            SQL, [now()]);

        $type = $this->option('recusar-renovacoes') ? ProviderEventType::PaymentFailed : ProviderEventType::PaymentSucceeded;
        $renewed = 0;
        foreach ($due as $row) {
            $subscription = $tenantTransaction->run($row->tenant_id, fn () => Subscription::withoutGlobalScope(TenantScope::class)
                ->with('plan')->whereKey($row->id)->first());
            $period = CarbonImmutable::parse($row->current_period_end)->format('YmdHis');

            if ($subscription !== null && $simulated->emit($subscription, $type, [
                'event_id' => "sim_evt_renew_{$subscription->id}_{$period}",
                'payment_reference' => "sim_pay_renew_{$subscription->id}_{$period}",
            ]) === 'processed') {
                $renewed++;
            }
        }

        $this->info('[SIMULAÇÃO] Renovações '.($type === ProviderEventType::PaymentSucceeded ? 'aprovadas' : 'recusadas').": {$renewed} de ".count($due).'.');
    }
}
