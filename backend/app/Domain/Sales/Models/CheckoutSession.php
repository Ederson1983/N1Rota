<?php

namespace App\Domain\Sales\Models;

use App\Domain\Sales\Enums\CheckoutSessionStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Sessão de pagamento aberta no provedor para uma intenção. Uma intenção
 * pode ter várias (nova tentativa após recusa ou abandono).
 *
 * @property string $id
 * @property string $intent_id
 * @property string $provider
 * @property string $provider_reference
 * @property string|null $checkout_url
 * @property CheckoutSessionStatus $status
 * @property string $initiate_event_id
 * @property CarbonImmutable $expires_at
 */
class CheckoutSession extends Model
{
    use HasUuids;

    protected $table = 'sales.checkout_sessions';

    protected $fillable = ['provider', 'provider_reference', 'checkout_url', 'initiate_event_id', 'expires_at'];

    protected $attributes = ['status' => 'open'];

    protected function casts(): array
    {
        return [
            'status' => CheckoutSessionStatus::class,
            'expires_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CheckoutIntent, $this> */
    public function intent(): BelongsTo
    {
        return $this->belongsTo(CheckoutIntent::class, 'intent_id');
    }

    public function isUsable(CarbonImmutable $now): bool
    {
        return $this->status->isReusable() && $this->expires_at->greaterThan($now);
    }
}
