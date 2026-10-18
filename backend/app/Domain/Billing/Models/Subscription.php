<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\BillingCycle;
use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Exceptions\InvalidSubscriptionTransition;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Assinatura do tenant. Toda mudança de estado passa por transitionTo(),
 * que valida a máquina de estados e grava o histórico.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $plan_id
 * @property SubscriptionStatus $status
 * @property string $provider
 * @property bool $is_simulated
 * @property string|null $provider_subscription_ref
 * @property CarbonImmutable|null $current_period_start
 * @property CarbonImmutable|null $current_period_end
 * @property CarbonImmutable|null $canceled_at
 * @property CarbonImmutable|null $ended_at
 * @property CarbonImmutable|null $last_provider_event_at
 * @property string|null $price_amount preço contratado (o catálogo pode mudar depois)
 * @property string|null $currency
 * @property string|null $billing_interval
 * @property CarbonImmutable|null $cancel_requested_at
 * @property CarbonImmutable|null $cancel_at
 * @property string|null $cancel_source
 * @property int|null $billing_anchor_day dia do mês das renovações (BillingCycle)
 * @property string|null $contract_document_id versão do Contrato de Assinatura aceita
 * @property string|null $contract_body_hash SHA-256 do texto aceito
 * @property PaymentMethod|null $payment_method forma de pagamento (provedores reais)
 */
class Subscription extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'billing.subscriptions';

    protected $fillable = ['plan_id', 'provider', 'is_simulated', 'provider_subscription_ref', 'payment_method'];

    protected $attributes = [
        'status' => 'pending',
        'current_period_start' => null,
        'current_period_end' => null,
        'canceled_at' => null,
        'ended_at' => null,
        'last_provider_event_at' => null,
        'cancel_requested_at' => null,
        'cancel_at' => null,
        'cancel_source' => null,
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'payment_method' => PaymentMethod::class,
            'is_simulated' => 'boolean',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'last_provider_event_at' => 'immutable_datetime',
            'price_amount' => 'decimal:2',
            'cancel_requested_at' => 'immutable_datetime',
            'cancel_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return HasMany<SubscriptionEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(SubscriptionEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    /** @return HasMany<PaymentTransaction, $this> */
    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class)->orderByDesc('occurred_at');
    }

    /** Registra as condições contratadas a partir do plano (preço, moeda, periodicidade). */
    public function applyContract(Plan $plan): void
    {
        $this->price_amount = $plan->price_amount;
        $this->currency = $plan->currency;
        $this->billing_interval = $plan->billing_interval->value;
    }

    /**
     * Receita recorrente mensal das condições contratadas (plano anual ÷ 12).
     * Calculada com bcmath para não acumular erro de ponto flutuante.
     */
    public function monthlyAmount(): string
    {
        $price = (string) ($this->price_amount ?? $this->plan?->price_amount ?? '0');
        $interval = $this->billing_interval ?? $this->plan?->billing_interval->value;

        return $interval === 'year' ? bcdiv($price, '12', 2) : bcadd($price, '0', 2);
    }

    /** Período informado pelo provedor; o primeiro define o dia-âncora das renovações. */
    public function startPeriod(CarbonImmutable $start, CarbonImmutable $end): void
    {
        $this->current_period_start = $start;
        $this->current_period_end = $end;
        $this->billing_anchor_day ??= BillingCycle::anchorDay($start);
    }

    /** Fim do próximo período a partir de $start, pela política de datas (provedor simulado). */
    public function nextPeriodEnd(CarbonImmutable $start): CarbonImmutable
    {
        return BillingCycle::periodEnd($start, $this->billing_anchor_day ?? BillingCycle::anchorDay($start), $this->billing_interval ?? $this->plan->billing_interval->value);
    }

    /** Liga a assinatura à versão exata do Contrato de Assinatura aceita. */
    public function attachContract(?object $document): void
    {
        if ($document !== null) {
            $this->contract_document_id = $document->id;
            $this->contract_body_hash = $document->body_hash;
        }
    }

    /** Vigência literal: sem fim informado pelo provedor, não há corte por data. */
    public function isWithinPeriod(CarbonImmutable $now): bool
    {
        return $this->current_period_end === null || $now->lessThan($this->current_period_end);
    }

    /** Cancelamento solicitado e ainda não efetivado pelo provedor. */
    public function hasScheduledCancellation(): bool
    {
        return $this->cancel_requested_at !== null && $this->status->isOpen();
    }

    /** Marco sem mudança de estado (ex.: cancelamento solicitado ou desfeito). */
    public function recordMilestone(EventSource $source, string $reason): void
    {
        $this->appendEvent($this->status, $this->status, $source, $reason, null);
    }

    /** Registra o estado inicial no histórico (assinatura recém-criada). */
    public function recordCreation(EventSource $source, ?string $reason = null, ?CarbonImmutable $occurredAt = null): void
    {
        $this->appendEvent(null, $this->status, $source, $reason, null, $occurredAt);
    }

    public function transitionTo(
        SubscriptionStatus $target,
        EventSource $source,
        ?string $reason = null,
        ?string $paymentEventId = null,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        $current = $this->status;

        if (! $current->canTransitionTo($target)) {
            throw InvalidSubscriptionTransition::between($current, $target);
        }

        $this->status = $target;
        $this->save();

        $this->appendEvent($current, $target, $source, $reason, $paymentEventId, $occurredAt);
    }

    private function appendEvent(
        ?SubscriptionStatus $from,
        SubscriptionStatus $to,
        EventSource $source,
        ?string $reason,
        ?string $paymentEventId,
        ?CarbonImmutable $occurredAt = null,
    ): void {
        $event = new SubscriptionEvent([
            'from_status' => $from,
            'to_status' => $to,
            'source' => $source,
            'reason' => $reason,
        ]);
        $event->tenant_id = $this->tenant_id;
        $event->subscription_id = $this->getKey();
        $event->payment_event_id = $paymentEventId;
        // MRR da assinatura depois da transição: só estados que geram receita recorrente.
        $event->monthly_amount = in_array($to, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true) ? $this->monthlyAmount() : '0.00';
        if ($occurredAt !== null) {
            $event->occurred_at = $occurredAt;
        }
        $event->save();
    }
}
