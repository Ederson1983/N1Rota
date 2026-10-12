<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Policies\TenantPolicy;
use Carbon\CarbonImmutable;
use Database\Factories\TenantFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Unidade lógica de dados e assinatura (doc. mestre §5).
 *
 * @property string $id
 * @property string $display_name
 * @property TenantStatus $status
 * @property string $timezone
 * @property string|null $city
 * @property list<string> $platforms
 * @property string|null $mei_annual_limit
 */
#[UseFactory(TenantFactory::class)]
#[UsePolicy(TenantPolicy::class)]
class Tenant extends Model
{
    /** @use HasFactory<TenantFactory> */
    use HasFactory, HasUuids;

    public const DEFAULT_TIMEZONE = 'America/Sao_Paulo';

    protected $table = 'core.tenants';

    protected $fillable = ['display_name', 'status', 'timezone', 'city', 'platforms'];

    protected $attributes = [
        'status' => 'active',
        'timezone' => self::DEFAULT_TIMEZONE,
        'platforms' => '[]',
    ];

    protected function casts(): array
    {
        return [
            'status' => TenantStatus::class,
            'platforms' => 'array',
            'mei_annual_limit' => 'decimal:2',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === TenantStatus::Active;
    }

    /** Data civil corrente no fuso do tenant (o legado usava UTC por engano). */
    public function today(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone)->startOfDay();
    }

    /** @return HasMany<TenantMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    /** @return HasMany<DriverProfile, $this> */
    public function driverProfiles(): HasMany
    {
        return $this->hasMany(DriverProfile::class);
    }
}
