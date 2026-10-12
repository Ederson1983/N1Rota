<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\ProfileStatus;
use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Policies\DriverProfilePolicy;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Vehicle\Models\MaintenanceRecord;
use App\Domain\Vehicle\Models\RentalPayment;
use Database\Factories\DriverProfileFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Perfil operacional do motorista (owner/renter), com dados financeiros
 * separados por perfil como no Rota Livre (rl_profiles).
 *
 * @property string $id
 * @property string $tenant_id
 * @property ProfileType $profile_type
 * @property ProfileStatus $status
 */
#[UseFactory(DriverProfileFactory::class)]
#[UsePolicy(DriverProfilePolicy::class)]
class DriverProfile extends Model
{
    /** @use HasFactory<DriverProfileFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    protected $table = 'finance.driver_profiles';

    protected $fillable = ['profile_type', 'status'];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'profile_type' => ProfileType::class,
            'status' => ProfileStatus::class,
        ];
    }

    public function isActive(): bool
    {
        return $this->status === ProfileStatus::Active;
    }

    /** @return HasMany<Earning, $this> */
    public function earnings(): HasMany
    {
        return $this->hasMany(Earning::class, 'profile_id');
    }

    /** @return HasMany<PersonalExpense, $this> */
    public function personalExpenses(): HasMany
    {
        return $this->hasMany(PersonalExpense::class, 'profile_id');
    }

    /** @return HasMany<Debt, $this> */
    public function debts(): HasMany
    {
        return $this->hasMany(Debt::class, 'profile_id');
    }

    /** @return HasMany<RentalPayment, $this> */
    public function rentalPayments(): HasMany
    {
        return $this->hasMany(RentalPayment::class, 'profile_id');
    }

    /** @return HasMany<MaintenanceRecord, $this> */
    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(MaintenanceRecord::class, 'profile_id');
    }

    /** @return HasMany<OperatingExpense, $this> */
    public function operatingExpenses(): HasMany
    {
        return $this->hasMany(OperatingExpense::class, 'profile_id');
    }
}
