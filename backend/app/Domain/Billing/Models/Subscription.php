<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\EventSource;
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
 */
class Subscription extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'billing.subscriptions';

    protected $fillable = ['plan_id', 'provider', 'is_simulated', 'provider_subscription_ref'];

    protected $attributes = [
        'status' => 'pending',
        'current_period_start' => null,
        'current_period_end' => null,
        'canceled_at' => null,
        'ended_at' => null,
        'last_provider_event_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'is_simulated' => 'boolean',
            'current_period_start' => 'immutable_datetime',
            'current_period_end' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'last_provider_event_at' => 'immutable_datetime',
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

    /** Vigência literal: sem fim informado pelo provedor, não há corte por data. */
    public function isWithinPeriod(CarbonImmutable $now): bool
    {
        return $this->current_period_end === null || $now->lessThan($this->current_period_end);
    }

    /** Registra o estado inicial no histórico (assinatura recém-criada). */
    public function recordCreation(EventSource $source, ?string $reason = null): void
    {
        $this->appendEvent(null, $this->status, $source, $reason, null);
    }

    public function transitionTo(
        SubscriptionStatus $target,
        EventSource $source,
        ?string $reason = null,
        ?string $paymentEventId = null,
    ): void {
        $current = $this->status;

        if (! $current->canTransitionTo($target)) {
            throw InvalidSubscriptionTransition::between($current, $target);
        }

        $this->status = $target;
        $this->save();

        $this->appendEvent($current, $target, $source, $reason, $paymentEventId);
    }

    private function appendEvent(
        ?SubscriptionStatus $from,
        SubscriptionStatus $to,
        EventSource $source,
        ?string $reason,
        ?string $paymentEventId,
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
        $event->save();
    }
}
