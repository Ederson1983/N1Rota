<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Histórico imutável de transições (o runtime não tem UPDATE/DELETE na tabela).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $subscription_id
 * @property SubscriptionStatus|null $from_status
 * @property SubscriptionStatus $to_status
 * @property EventSource $source
 * @property string|null $reason
 * @property string|null $payment_event_id
 * @property CarbonImmutable $occurred_at
 */
class SubscriptionEvent extends Model
{
    use BelongsToTenant, HasUuids;

    public const CREATED_AT = 'occurred_at';

    public const UPDATED_AT = null;

    protected $table = 'billing.subscription_events';

    protected $fillable = ['from_status', 'to_status', 'source', 'reason'];

    protected function casts(): array
    {
        return [
            'from_status' => SubscriptionStatus::class,
            'to_status' => SubscriptionStatus::class,
            'source' => EventSource::class,
            'occurred_at' => 'immutable_datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('O histórico de assinatura é somente inclusão.'));
        static::deleting(fn () => throw new LogicException('O histórico de assinatura é somente inclusão.'));
    }
}
