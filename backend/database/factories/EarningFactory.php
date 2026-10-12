<?php

namespace Database\Factories;

use App\Domain\Finance\Enums\AmountBasis;
use App\Domain\Finance\Enums\Platform;
use App\Domain\Finance\Enums\Shift;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use Database\Factories\Concerns\CreatesWithinTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Use com ->forProfile($profile): tenant e perfil são definidos juntos,
 * respeitando a FK composta (tenant_id, profile_id).
 *
 * @extends Factory<Earning>
 */
class EarningFactory extends Factory
{
    use CreatesWithinTenant;

    protected $model = Earning::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'work_date' => now(Tenant::DEFAULT_TIMEZONE)->subDays(fake()->numberBetween(0, 5))->toDateString(),
            'platform' => fake()->randomElement(Platform::cases()),
            'shift' => fake()->randomElement(Shift::cases()),
            'amount' => number_format(fake()->randomFloat(2, 50, 400), 2, '.', ''),
            'amount_basis' => AmountBasis::Net,
            'tips' => '0.00',
            'rides_count' => fake()->numberBetween(1, 25),
            'distance_km' => number_format(fake()->randomFloat(1, 10, 250), 3, '.', ''),
            'worked_minutes' => fake()->numberBetween(60, 600),
            'created_by' => User::factory(),
        ];
    }

    public function forProfile(DriverProfile $profile): static
    {
        return $this->state(fn () => [
            'tenant_id' => $profile->tenant_id,
            'profile_id' => $profile->id,
        ]);
    }
}
