<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;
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
    ];

    /** Folga para o provedor confirmar a renovação depois do vencimento. */
    private const RENEWAL_GRACE_HOURS = 24;

    /** @return list<array{code: string, label: string, subscription_id: string|null, detail: string}> */
    public function run(bool $simulated, ?CarbonImmutable $now = null): array
    {
        $now ??= now()->toImmutable();
        $found = [];
        $add = function (string $code, ?string $subscription, string $detail) use (&$found): void {
            $found[] = ['code' => $code, 'label' => self::CHECKS[$code], 'subscription_id' => $subscription, 'detail' => $detail];
        };

        $subscriptions = collect(DB::select(
            'select id, status, price_amount, billing_interval, current_period_start, current_period_end, provider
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
}
