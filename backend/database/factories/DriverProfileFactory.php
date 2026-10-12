<?php

namespace Database\Factories;

use App\Domain\Finance\Enums\ProfileStatus;
use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Tenancy\Models\Tenant;
use Database\Factories\Concerns\CreatesWithinTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DriverProfile>
 */
class DriverProfileFactory extends Factory
{
    use CreatesWithinTenant;

    protected $model = DriverProfile::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'tenant_id' => Tenant::factory(),
            'profile_type' => ProfileType::Owner,
            'status' => ProfileStatus::Active,
        ];
    }

    public function renter(): static
    {
        return $this->state(fn () => ['profile_type' => ProfileType::Renter]);
    }

    public function archived(): static
    {
        return $this->state(fn () => ['status' => ProfileStatus::Archived]);
    }
}
