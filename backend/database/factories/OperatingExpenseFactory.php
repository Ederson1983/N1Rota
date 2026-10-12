<?php

namespace Database\Factories;

use App\Domain\Finance\Enums\OperatingExpenseCategory;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use Database\Factories\Concerns\CreatesWithinTenant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Use com ->forProfile($profile) para respeitar a FK composta.
 *
 * @extends Factory<OperatingExpense>
 */
class OperatingExpenseFactory extends Factory
{
    use CreatesWithinTenant;

    protected $model = OperatingExpense::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'expense_date' => now(Tenant::DEFAULT_TIMEZONE)->subDays(fake()->numberBetween(0, 5))->toDateString(),
            'category' => OperatingExpenseCategory::Toll,
            'description' => null,
            'amount' => number_format(fake()->randomFloat(2, 5, 150), 2, '.', ''),
            'fuel_liters' => null,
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

    public function fuel(string $liters): static
    {
        return $this->state(fn () => [
            'category' => OperatingExpenseCategory::Fuel,
            'fuel_liters' => $liters,
        ]);
    }
}
