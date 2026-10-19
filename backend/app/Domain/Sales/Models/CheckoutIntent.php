<?php

namespace App\Domain\Sales\Models;

use App\Domain\Billing\Models\Plan;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\Enums\IntentStatus;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Intenção de contratação: liga plano, interessado, atribuição de campanha
 * e as sessões de checkout até o pagamento confirmado e a ativação da conta.
 *
 * @property string $id
 * @property string $public_id
 * @property string|null $lead_id
 * @property string $plan_id
 * @property IntentStatus $status
 * @property string|null $user_id
 * @property string|null $tenant_id
 * @property string|null $provider
 * @property bool $is_simulated
 * @property string|null $provider_subscription_ref
 * @property string|null $subscription_id
 * @property string|null $first_payment_ref
 * @property array<string, string> $attribution
 * @property array<string, bool> $consent
 * @property string|null $review_reason
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $paid_at
 * @property CarbonImmutable|null $activated_at
 * @property CarbonImmutable $created_at
 */
class CheckoutIntent extends Model
{
    use HasUuids;

    /** Comprimento do identificador público (base62, ~190 bits de entropia). */
    public const PUBLIC_ID_LENGTH = 32;

    protected $table = 'sales.checkout_intents';

    protected $fillable = ['plan_id', 'lead_id', 'user_id', 'tenant_id', 'attribution', 'consent', 'expires_at'];

    protected $attributes = [
        'status' => 'identified',
        'is_simulated' => false,
        'attribution' => '{}',
        'consent' => '{}',
        'review_reason' => null,
        'paid_at' => null,
        'activated_at' => null,
    ];

    protected static function booted(): void
    {
        static::creating(function (self $intent): void {
            $intent->public_id ??= Str::random(self::PUBLIC_ID_LENGTH);
        });
    }

    protected function casts(): array
    {
        return [
            'status' => IntentStatus::class,
            'is_simulated' => 'boolean',
            'attribution' => 'array',
            'consent' => 'array',
            'expires_at' => 'immutable_datetime',
            'paid_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<Plan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CheckoutSession, $this> */
    public function sessions(): HasMany
    {
        return $this->hasMany(CheckoutSession::class, 'intent_id')->orderByDesc('created_at');
    }

    public function isExpired(CarbonImmutable $now): bool
    {
        return $this->status === IntentStatus::Expired
            || ($this->status->awaitsPayment() && $this->expires_at->lessThanOrEqualTo($now));
    }

    /** E-mail de quem vai receber a ativação: o da conta (se houver) ou o do interessado. */
    public function contactEmail(): ?string
    {
        return $this->user?->email ?? $this->lead?->email;
    }

    public function utm(string $key): ?string
    {
        $value = $this->attribution[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    public function hasAdvertisingConsent(): bool
    {
        return ($this->consent['advertising'] ?? false) === true;
    }
}
