<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Tentativa de pagamento informada pelo provedor. is_simulated marca as do
 * provedor de simulação: nunca são cobranças reais.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $subscription_id
 * @property string $provider
 * @property bool $is_simulated
 * @property string $provider_reference
 * @property string $amount
 * @property string $currency
 * @property PaymentStatus $status
 * @property string|null $failure_reason
 * @property string|null $payment_event_id
 * @property CarbonImmutable $occurred_at
 */
class PaymentTransaction extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'billing.payment_transactions';

    protected $fillable = ['provider', 'is_simulated', 'provider_reference', 'amount', 'currency', 'status', 'failure_reason', 'occurred_at'];

    protected $attributes = [
        'failure_reason' => null,
        'payment_event_id' => null,
        'due_date' => null,
    ];

    protected function casts(): array
    {
        return [
            'is_simulated' => 'boolean',
            'amount' => 'decimal:2',
            'status' => PaymentStatus::class,
            'occurred_at' => 'immutable_datetime',
            'due_date' => 'immutable_date',
        ];
    }
}
