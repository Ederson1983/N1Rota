<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Gateway\Asaas\AsaasException;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\GatewayRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Conciliação local entre assinaturas, cobranças e eventos do provedor.
 *
 * Confronta o que o N1Rota registrou e aponta divergências; nunca corrige
 * sozinha (correções passam pela máquina de estados, pelo painel ou pelo
 * provedor). Lê só pelas funções SECURITY DEFINER do schema admin e trata um
 * universo por vez: real ou simulado. A conferência contra o extrato de um
 * provedor real depende da integração escolhida.
 */
final class Reconciliation
{
    public const CHECKS = [
        'active_without_payment' => 'Assinatura ativa sem pagamento aprovado',
        'active_period_expired' => 'Assinatura ativa com vigência vencida e sem renovação',
        'payment_not_applied' => 'Pagamento aprovado sem atualização da assinatura',
        'refund_still_active' => 'Estorno registrado com assinatura ainda ativa',
        'amount_mismatch' => 'Cobrança com valor diferente do preço contratado',
        'duplicate_charge' => 'Duas cobranças aprovadas no mesmo período',
        'webhook_failed' => 'Evento do provedor com falha de processamento',
        'provider_payment_missing' => 'Pagamento confirmado no provedor e não registrado no N1Rota',
        'provider_charge_after_cancel' => 'Cobrança em aberto no provedor após o cancelamento',
        'provider_renewal_missing' => 'Renovação ainda não gerada no provedor',
    ];

    /** O Asaas gera a cobrança ~40 dias antes do vencimento; a menos disso, ela já deveria existir. */
    private const RENEWAL_EXPECTED_DAYS = 35;

    public function __construct(private readonly GatewayRegistry $gateways) {}

    /** Folga para o provedor confirmar a renovação depois do vencimento. */
    private const RENEWAL_GRACE_HOURS = 24;

    /** @return list<array{code: string, label: string, subscription_id: string|null, detail: string}> */
    public function run(bool $simulated, ?CarbonImmutable $now = null, bool $withProvider = false): array
    {
        $now ??= now()->toImmutable();
        $found = [];
        $add = function (string $code, ?string $subscription, string $detail) use (&$found): void {
            $found[] = ['code' => $code, 'label' => self::CHECKS[$code], 'subscription_id' => $subscription, 'detail' => $detail];
        };

        $subscriptions = collect(DB::select(
            'select id, status, price_amount, billing_interval, current_period_start, current_period_end, provider,
                    provider_subscription_ref, cancel_at
               from admin.billing_subscriptions() where is_simulated = ?',
            [$simulated],
        ))->keyBy('id');
        $payments = collect(DB::select(
            'select id, subscription_id, status, amount, provider_reference, occurred_at
               from admin.billing_transactions() where is_simulated = ? order by occurred_at',
            [$simulated],
        ))->groupBy('subscription_id');

        foreach ($subscriptions as $id => $subscription) {
            $list = $payments->get($id, collect());
            $succeeded = $list->where('status', 'succeeded');
            $latest = $list->last();

            if ($subscription->status === 'active' && $succeeded->isEmpty()) {
                $add('active_without_payment', $id, 'Nenhuma cobrança aprovada justifica o acesso.');
            }

            if ($subscription->status === 'active' && $subscription->current_period_end !== null
                && CarbonImmutable::parse($subscription->current_period_end)->addHours(self::RENEWAL_GRACE_HOURS)->lessThan($now)) {
                $add('active_period_expired', $id, 'Vigência terminou em '.CarbonImmutable::parse($subscription->current_period_end)->format('d/m/Y').'.');
            }

            if ($latest !== null && $latest->status === 'succeeded' && in_array($subscription->status, ['pending', 'past_due'], true)
                && CarbonImmutable::parse($latest->occurred_at)->addMinutes(10)->lessThan($now)) {
                $add('payment_not_applied', $id, "Pagamento {$latest->provider_reference} aprovado; assinatura em {$subscription->status}.");
            }

            if ($latest !== null && $latest->status === 'refunded' && $subscription->status === 'active') {
                $add('refund_still_active', $id, "Pagamento {$latest->provider_reference} estornado.");
            }

            foreach ($succeeded as $payment) {
                if ($subscription->price_amount !== null && bccomp((string) $payment->amount, (string) $subscription->price_amount, 2) !== 0) {
                    $add('amount_mismatch', $id, "Cobrança {$payment->provider_reference}: {$payment->amount} × contratado {$subscription->price_amount}.");
                }
            }

            // Dois pagamentos aprovados mais próximos que meio ciclo indicam cobrança em duplicidade.
            $minimumGapDays = ($subscription->billing_interval ?? 'month') === 'year' ? 180 : 15;
            $previous = null;
            foreach ($succeeded as $payment) {
                $at = CarbonImmutable::parse($payment->occurred_at);
                if ($previous !== null && $previous->diffInDays($at) < $minimumGapDays) {
                    $add('duplicate_charge', $id, "Cobranças aprovadas em {$previous->format('d/m/Y')} e {$at->format('d/m/Y')}.");
                }
                $previous = $at;
            }
        }

        if ($withProvider) {
            $this->compareWithProvider($subscriptions->all(), $payments, $add, $now);
        }

        $failed = DB::select(
            "select w.id, w.subscription_id, w.event_type, w.received_at from admin.billing_webhook_events() w
              where w.processing_status = 'failed' and (w.provider = 'simulated') = ?",
            [$simulated],
        );
        foreach ($failed as $event) {
            $add('webhook_failed', $event->subscription_id, "Evento {$event->event_type} recebido em ".CarbonImmutable::parse($event->received_at)->format('d/m/Y H:i').'.');
        }

        return $found;
    }

    /**
     * Extrato do provedor (Asaas) × registros do N1Rota, por assinatura ainda
     * relevante: pagamento confirmado lá sem registro aqui (webhook perdido) e
     * cobrança em aberto com vencimento depois do cancelamento (cobrança indevida).
     *
     * @param  array<string, object>  $subscriptions
     * @param  Collection<string, Collection<int, object>>  $payments
     */
    private function compareWithProvider(array $subscriptions, Collection $payments, callable $add, CarbonImmutable $now): void
    {
        $gateway = $this->gateways->forProvider(AsaasGateway::NAME);
        if (! $gateway instanceof AsaasGateway) {
            return;
        }

        foreach ($subscriptions as $id => $subscription) {
            if ($subscription->provider !== AsaasGateway::NAME || $subscription->provider_subscription_ref === null
                || in_array($subscription->status, ['expired'], true)) {
                continue;
            }

            try {
                $remote = $gateway->paymentsSnapshot($subscription->provider_subscription_ref);
            } catch (AsaasException $exception) {
                report($exception);

                continue;
            }

            $local = $payments->get($id, collect())->keyBy('provider_reference');
            $cancelAt = $subscription->cancel_at === null ? null : CarbonImmutable::parse($subscription->cancel_at);

            foreach ($remote as $payment) {
                if ($payment['paid'] && ($local->get($payment['id'])->status ?? null) !== 'succeeded' && ($local->get($payment['id'])->status ?? null) !== 'refunded') {
                    $add('provider_payment_missing', $id, "Cobrança {$payment['id']} (vencimento {$payment['due_date']->format('d/m/Y')}) confirmada no provedor.");
                }
                if ($payment['open'] && $cancelAt !== null && $payment['due_date']->greaterThanOrEqualTo($cancelAt->setTimezone('America/Sao_Paulo')->startOfDay())) {
                    $add('provider_charge_after_cancel', $id, "Cobrança {$payment['id']} com vencimento em {$payment['due_date']->format('d/m/Y')} ainda em aberto.");
                }
            }

            // Ativa, sem cancelamento e perto do vencimento: a cobrança da renovação já deveria existir
            // (ex.: depois de desfazer um cancelamento, o Asaas a gera na rotina dele).
            if ($subscription->status === 'active' && $cancelAt === null && $subscription->current_period_end !== null) {
                $nextDue = CarbonImmutable::parse($subscription->current_period_end)->setTimezone('America/Sao_Paulo')->startOfDay();
                $covered = collect($remote)->contains(fn (array $payment): bool => $payment['due_date']->equalTo($nextDue));
                if (! $covered && $nextDue->greaterThan($now) && $now->diffInDays($nextDue) <= self::RENEWAL_EXPECTED_DAYS) {
                    $add('provider_renewal_missing', $id, "Sem cobrança no provedor para o vencimento de {$nextDue->format('d/m/Y')}.");
                }
            }
        }
    }
}
