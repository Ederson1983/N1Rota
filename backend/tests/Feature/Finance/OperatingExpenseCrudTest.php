<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ProfileStatus;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class OperatingExpenseCrudTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));

        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    public function test_driver_registers_fuel_with_liters(): void
    {
        $response = $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload([
                'category' => 'fuel',
                'amount' => '250.37',
                'fuel_liters' => '41.5',
                'description' => '  Posto Shell  ',
            ]));

        $response->assertCreated()
            ->assertJsonPath('data.category', 'fuel')
            ->assertJsonPath('data.amount', '250.37')
            ->assertJsonPath('data.fuel_liters', '41.500')
            ->assertJsonPath('data.description', 'Posto Shell');

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseHas('finance.operating_expenses', [
            'id' => $response->json('data.id'),
            'tenant_id' => $this->profile->tenant_id,
            'profile_id' => $this->profile->id,
            'created_by' => $this->driver->id,
        ]));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): array
    {
        return [
            'litros fora de combustível' => [['category' => 'toll', 'fuel_liters' => '10'], 'fuel_liters'],
            'categoria desconhecida' => [['category' => 'food'], 'category'],
            'valor zero' => [['amount' => '0'], 'amount'],
            'três casas decimais' => [['amount' => '1.999'], 'amount'],
            'data futura' => [['expense_date' => '2026-10-16'], 'expense_date'],
            'litros negativos' => [['category' => 'fuel', 'fuel_liters' => '-2'], 'fuel_liters'],
            'descrição longa' => [['description' => str_repeat('x', 256)], 'description'],
            'tenant do cliente' => [['tenant_id' => '00000000-0000-0000-0000-000000000000'], 'tenant_id'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_expense_is_rejected(array $override, string $field): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload($override))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor($field, 'error.fields');

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseCount('finance.operating_expenses', 0));
    }

    public function test_listing_filters_by_month_and_category(): void
    {
        $this->expense(['expense_date' => '2026-10-02', 'category' => 'toll']);
        $this->expense(['expense_date' => '2026-10-10', 'category' => 'fuel', 'fuel_liters' => '20']);
        $this->expense(['expense_date' => '2026-09-30', 'category' => 'fuel', 'fuel_liters' => '10']);

        $this->actingAsDriver($this->driver)
            ->getJson($this->url())
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.expense_date', '2026-10-10');

        $this->actingAsDriver($this->driver)
            ->getJson($this->url().'?category=fuel')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.category', 'fuel');

        $this->actingAsDriver($this->driver)
            ->getJson($this->url().'?month=2026-09&category=fuel')
            ->assertJsonCount(1, 'data');

        $this->actingAsDriver($this->driver)
            ->getJson($this->url().'?category=food')
            ->assertUnprocessable();
    }

    public function test_driver_updates_and_changing_category_clears_liters_requirement(): void
    {
        $expense = $this->expense(['category' => 'fuel', 'fuel_liters' => '30']);

        $this->actingAsDriver($this->driver)
            ->putJson($this->url($expense), $this->payload(['category' => 'car_wash', 'amount' => '40.00']))
            ->assertOk()
            ->assertJsonPath('data.category', 'car_wash')
            ->assertJsonPath('data.fuel_liters', null);

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseHas('finance.operating_expenses', [
            'id' => $expense->id,
            'updated_by' => $this->driver->id,
            'fuel_liters' => null,
        ]));
    }

    public function test_deletion_is_logical(): void
    {
        $expense = $this->expense();

        $this->actingAsDriver($this->driver)->deleteJson($this->url($expense))->assertNoContent();

        $this->asTenantOf($this->driver, fn () => $this->assertSoftDeleted('finance.operating_expenses', ['id' => $expense->id]));
        $this->actingAsDriver($this->driver)->getJson($this->url())->assertJsonCount(0, 'data');
    }

    public function test_archived_profile_does_not_accept_new_costs(): void
    {
        $this->asTenantOf($this->driver, fn () => DriverProfile::withoutGlobalScopes()->whereKey($this->profile->id)->update(['status' => ProfileStatus::Archived]));

        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload())
            ->assertForbidden();
    }

    private function expense(array $attributes = []): OperatingExpense
    {
        return OperatingExpense::factory()->forProfile($this->profile)->create(array_merge([
            'expense_date' => '2026-10-05',
            'created_by' => $this->driver->id,
        ], $attributes));
    }

    private function url(?OperatingExpense $expense = null): string
    {
        $url = "/api/v1/profiles/{$this->profile->id}/operating-expenses";

        return $expense === null ? $url : "{$url}/{$expense->id}";
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'expense_date' => '2026-10-15',
            'category' => 'toll',
            'amount' => '12.40',
        ], $overrides);
    }
}
