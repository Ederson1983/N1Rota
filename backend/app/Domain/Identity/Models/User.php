<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Notifications\ResetPasswordNotification;
use App\Domain\Identity\Notifications\VerifyEmailNotification;
use App\Domain\Tenancy\Enums\MembershipStatus;
use App\Domain\Tenancy\Models\TenantMembership;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;

/**
 * Identidade autenticável. Não é sinônimo de tenant (doc. mestre §5).
 *
 * @property string $id
 * @property string $name
 * @property string $email
 * @property UserStatus $status
 * @property bool $commercial_registration
 * @property string|null $phone E.164 (+55...), opcional
 * @property Carbon|null $last_seen_at
 */
#[UseFactory(UserFactory::class)]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable;

    protected $table = 'core.users';

    protected $fillable = ['name', 'email', 'password', 'status'];

    protected $attributes = [
        'status' => 'active',
        // Explícito para que a instância recém-criada tenha todos os atributos lidos pelos Resources.
        'email_verified_at' => null,
        'remember_token' => null,
        'phone' => null,
        'last_seen_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'commercial_registration' => 'boolean',
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'status' => UserStatus::class,
            'last_seen_at' => 'datetime',
        ];
    }

    /** E-mail sempre normalizado; o banco rejeita valores fora do padrão. */
    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => mb_strtolower(trim($value)),
        );
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyEmailNotification);
    }

    /** @param  string  $token */
    public function sendPasswordResetNotification(#[\SensitiveParameter] $token): void
    {
        $this->notify(new ResetPasswordNotification($token));
    }

    public function isActive(): bool
    {
        return $this->status === UserStatus::Active;
    }

    /** A pendência comercial nunca é levantada por confirmação de e-mail ou troca de senha. */
    public function isPendingCommercialActivation(): bool
    {
        return $this->status === UserStatus::PendingActivation && $this->commercial_registration === true;
    }

    /** @return HasMany<TenantMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    /** @return HasMany<TenantMembership, $this> */
    public function activeMemberships(): HasMany
    {
        return $this->memberships()->where('status', MembershipStatus::Active);
    }
}
