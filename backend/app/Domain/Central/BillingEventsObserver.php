<?php

namespace App\Domain\Central;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Publica na outbox da Central os fatos do billing, na mesma transação em que o N1Rota os grava
 * (observadores de modelo; o N1Rota continua o único emissor e o dono do acesso):
 *  - assinatura criada/alterada/encerrada → subscription.started|updated|cancelled (snapshot);
 *  - transação de pagamento → charge.created|updated (snapshot da cobrança) e, na confirmação ou no
 *    estorno, os fatos payment.confirmed / payment.refunded com a referência do provedor (a
 *    Central reconhece o mesmo pagamento observado pelo webhook do gateway).
 * O N1Rota não guarda a taxa nem o líquido do provedor: esses campos não são enviados (desconhecidos).
 */
final class BillingEventsObserver
{
    public function __construct(private readonly CentralOutbox $outbox) {}

    public function subscriptionCreated(Subscription $subscription): void
    {
        $this->outbox->record('subscription.started', 'subscription', (string) $subscription->getKey(), self::subscriptionPayload($subscription));
    }

    public function subscriptionUpdated(Subscription $subscription): void
    {
        $tracked = ['status', 'plan_id', 'current_period_end', 'canceled_at', 'ended_at', 'price_amount', 'billing_interval', 'payment_method'];
        if (! $subscription->wasChanged($tracked)) {
            return;
        }
        $type = in_array($subscription->status, [SubscriptionStatus::Canceled, SubscriptionStatus::Expired], true) ? 'subscription.cancelled' : 'subscription.updated';
        $this->outbox->record($type, 'subscription', (string) $subscription->getKey(), self::subscriptionPayload($subscription));
    }

    public function transactionCreated(PaymentTransaction $transaction): void
    {
        $this->transactionChanged($transaction, true, null);
    }

    public function transactionUpdated(PaymentTransaction $transaction): void
    {
        if ($transaction->wasChanged(['status', 'amount', 'due_date'])) {
            $this->transactionChanged($transaction, false, $transaction->getOriginal('status'));
        }
    }

    private function transactionChanged(PaymentTransaction $transaction, bool $created, ?PaymentStatus $previous): void
    {
        $id = (string) $transaction->getKey();
        $this->outbox->record($created ? 'charge.created' : ($transaction->status === PaymentStatus::Canceled ? 'charge.cancelled' : 'charge.updated'),
            'charge', $id, self::chargePayload($transaction));
        $becamePaid = $transaction->status === PaymentStatus::Succeeded && $previous !== PaymentStatus::Succeeded;
        if ($becamePaid) {
            $this->outbox->record('payment.confirmed', 'payment', $id, self::paymentPayload($transaction), $transaction->occurred_at);
        }
        if ($transaction->status === PaymentStatus::Refunded && $previous === PaymentStatus::Succeeded) {
            $this->outbox->record('payment.refunded', 'payment', $id, self::refundPayload($transaction), $transaction->occurred_at);
        }
    }

    /**
     * Pagamento confirmado: o mesmo corpo no evento ao vivo e na carga inicial (identidade igual na
     * Central). Sem fee/net: o provedor não os informa aqui; a Central registra "taxa desconhecida".
     *
     * @return array<string, mixed>
     */
    public static function paymentPayload(PaymentTransaction $t): array
    {
        $id = (string) $t->getKey();

        return ['payment_id' => $id, 'charge_id' => $id, 'gross' => self::money($t->amount), 'paid_on' => self::day($t->occurred_at), 'provider' => self::provider($t)];
    }

    /** @return array<string, mixed> */
    public static function refundPayload(PaymentTransaction $t): array
    {
        $id = (string) $t->getKey();

        return ['payment_id' => $id, 'adjustment_id' => $id.':refund', 'amount' => self::money($t->amount), 'occurred_on' => self::day($t->occurred_at), 'provider' => self::provider($t)];
    }

    /** @return array<string, mixed> */
    public static function subscriptionPayload(Subscription $s): array
    {
        $plan = Plan::query()->find($s->plan_id);
        $amount = $s->price_amount ?? $plan?->price_amount ?? '0.00';
        $interval = (string) ($s->billing_interval ?? $plan?->billing_interval?->value ?? $plan?->billing_interval ?? 'month');

        return [
            'subscription_id' => (string) $s->getKey(), 'customer' => self::customer((string) $s->tenant_id),
            'plan' => ['code' => (string) ($plan->code ?? 'desconhecido'), 'name' => (string) ($plan->name ?? 'Plano')],
            'amount' => self::money($amount), 'currency' => 'BRL', 'interval' => $interval === 'year' ? 'yearly' : 'monthly',
            'status' => $s->status === SubscriptionStatus::Canceled ? 'cancelled' : $s->status->value,
            'started_at' => self::iso($s->created_at), 'current_period_end' => self::iso($s->current_period_end), 'cancelled_at' => self::iso($s->canceled_at ?? $s->ended_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function chargePayload(PaymentTransaction $t): array
    {
        $due = $t->getAttribute('due_date');

        return [
            'charge_id' => (string) $t->getKey(), 'subscription_id' => (string) $t->subscription_id, 'customer_id' => (string) $t->tenant_id,
            'amount' => self::money($t->amount), 'due_on' => $due === null ? null : CarbonImmutable::parse($due)->toDateString(),
            'status' => match ($t->status) {
                PaymentStatus::Succeeded => 'paid',
                PaymentStatus::Refunded => 'refunded',
                PaymentStatus::Canceled => 'cancelled',
                PaymentStatus::Failed => 'overdue',
                default => 'pending',
            },
            'provider' => self::provider($t),
        ];
    }

    /** @return array{id: string, name: string, email: string|null} */
    private static function customer(string $tenantId): array
    {
        $row = DB::table('core.tenants as t')
            ->leftJoin('core.tenant_memberships as m', fn ($j) => $j->on('m.tenant_id', '=', 't.id')->where('m.role', 'owner'))
            ->leftJoin('core.users as u', 'u.id', '=', 'm.user_id')
            ->where('t.id', $tenantId)->first(['t.display_name', 'u.email']);

        return ['id' => $tenantId, 'name' => (string) ($row->display_name ?? 'Conta N1Rota'), 'email' => $row->email ?? null];
    }

    /** @return array{key: string, account: null, payment_id: string} */
    private static function provider(PaymentTransaction $t): array
    {
        return ['key' => (string) $t->provider, 'account' => null, 'payment_id' => (string) $t->provider_reference];
    }

    private static function money(mixed $value): string
    {
        return self::exact((string) $value);
    }

    /** Normaliza "10" / "10.5" para duas casas sem ponto flutuante. */
    private static function exact(string $value): string
    {
        [$int, $dec] = array_pad(explode('.', $value), 2, '');

        return ($int === '' ? '0' : $int).'.'.str_pad(substr($dec, 0, 2), 2, '0');
    }

    private static function day(mixed $instant): string
    {
        return CarbonImmutable::parse($instant)->setTimezone('America/Sao_Paulo')->toDateString();
    }

    private static function iso(mixed $instant): ?string
    {
        return $instant === null ? null : CarbonImmutable::parse($instant)->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
