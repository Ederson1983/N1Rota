<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ProfileStatus;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class EarningCrudTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        // 2026-10-15 12:00 em São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));

        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    public function test_driver_registers_earning_with_exact_decimal_values(): void
    {
        $response = $this->actingAsDriver($this->driver)
            ->postJson($this->earningsUrl(), $this->payload([
                'amount' => '187.35',
                'tips' => '12.65',
                'rides_count' => 14,
                'distance_km' => '152.4',
                'worked_minutes' => 510,
            ]));

        $response->assertCreated()
            ->assertJsonPath('data.amount', '187.35')
            ->assertJsonPath('data.tips', '12.65')
            ->assertJsonPath('data.received_total', '200.00')
            ->assertJsonPath('data.amount_basis', 'net')
            ->assertJsonPath('data.distance_km', '152.400')
            ->assertJsonPath('data.worked_minutes', 510)
            ->assertJsonPath('data.profile_id', $this->profile->id);

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseHas('finance.earnings', [
            'id' => $response->json('data.id'),
            'tenant_id' => $this->profile->tenant_id,
            'profile_id' => $this->profile->id,
            'amount' => '187.35',
            'created_by' => $this->driver->id,
        ]));
    }

    public function test_optional_fields_default_to_zero(): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->earningsUrl(), $this->payload())
            ->assertCreated()
            ->assertJsonPath('data.tips', '0.00')
            ->assertJsonPath('data.rides_count', 0)
            ->assertJsonPath('data.distance_km', '0.000')
            ->assertJsonPath('data.worked_minutes', 0);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): array
    {
        return [
            'valor zero' => [['amount' => '0'], 'amount'],
            'valor negativo' => [['amount' => '-5.00'], 'amount'],
            'três casas decimais' => [['amount' => '10.555'], 'amount'],
            'valor acima do limite' => [['amount' => '100000.01'], 'amount'],
            'gorjeta negativa' => [['tips' => '-1'], 'tips'],
            'data futura' => [['work_date' => '2026-10-16'], 'work_date'],
            'data inválida' => [['work_date' => '2026-02-30'], 'work_date'],
            'plataforma desconhecida' => [['platform' => 'taxi'], 'platform'],
            'turno desconhecido' => [['shift' => 'evening'], 'shift'],
            'base desconhecida' => [['amount_basis' => 'liquid'], 'amount_basis'],
            'minutos acima de 24h' => [['worked_minutes' => 1441], 'worked_minutes'],
            'corridas fracionadas' => [['rides_count' => 2.5], 'rides_count'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_earning_is_rejected(array $override, string $field): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->earningsUrl(), $this->payload($override))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor($field, 'error.fields');

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseCount('finance.earnings', 0));
    }

    public function test_listing_is_filtered_by_month_and_ordered_by_date(): void
    {
        $this->createEarning('2026-10-03');
        $this->createEarning('2026-10-14');
        $this->createEarning('2026-09-30');

        $this->actingAsDriver($this->driver)
            ->getJson($this->earningsUrl())
            ->assertOk()
            ->assertJsonPath('period.month', '2026-10')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.work_date', '2026-10-14')
            ->assertJsonPath('data.1.work_date', '2026-10-03');

        $this->actingAsDriver($this->driver)
            ->getJson($this->earningsUrl().'?month=2026-09')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.work_date', '2026-09-30');
    }

    public function test_invalid_month_filter_is_rejected(): void
    {
        $this->actingAsDriver($this->driver)
            ->getJson($this->earningsUrl().'?month=2026-13')
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('month', 'error.fields');
    }

    public function test_driver_updates_own_earning(): void
    {
        $earning = $this->createEarning('2026-10-10');

        $this->actingAsDriver($this->driver)
            ->putJson($this->earningsUrl($earning), $this->payload([
                'work_date' => '2026-10-11',
                'amount' => '99.90',
                'amount_basis' => 'gross',
            ]))
            ->assertOk()
            ->assertJsonPath('data.amount', '99.90')
            ->assertJsonPath('data.amount_basis', 'gross')
            ->assertJsonPath('data.work_date', '2026-10-11');

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseHas('finance.earnings', [
            'id' => $earning->id,
            'amount' => '99.90',
            'updated_by' => $this->driver->id,
        ]));
    }

    public function test_deletion_is_logical_and_hides_the_record(): void
    {
        $earning = $this->createEarning('2026-10-10');

        $this->actingAsDriver($this->driver)
            ->deleteJson($this->earningsUrl($earning))
            ->assertNoContent();

        $this->asTenantOf($this->driver, fn () => $this->assertSoftDeleted('finance.earnings', ['id' => $earning->id]));

        $this->actingAsDriver($this->driver)->getJson($this->earningsUrl($earning))->assertNotFound();
        $this->actingAsDriver($this->driver)->getJson($this->earningsUrl())->assertJsonCount(0, 'data');
    }

    public function test_archived_profile_does_not_accept_new_earnings(): void
    {
        $this->asTenantOf($this->driver, fn () => DriverProfile::withoutGlobalScopes()->whereKey($this->profile->id)->update(['status' => ProfileStatus::Archived]));

        $this->actingAsDriver($this->driver)
            ->postJson($this->earningsUrl(), $this->payload())
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');
    }

    private function createEarning(string $workDate): Earning
    {
        return Earning::factory()->forProfile($this->profile)->create([
            'work_date' => $workDate,
            'created_by' => $this->driver->id,
        ]);
    }

    private function earningsUrl(?Earning $earning = null): string
    {
        $url = "/api/v1/profiles/{$this->profile->id}/earnings";

        return $earning === null ? $url : "{$url}/{$earning->id}";
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'work_date' => '2026-10-15',
            'platform' => 'uber',
            'shift' => 'morning',
            'amount' => '150.00',
            'amount_basis' => 'net',
        ], $overrides);
    }
}
