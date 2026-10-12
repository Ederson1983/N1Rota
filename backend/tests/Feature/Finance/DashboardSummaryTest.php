<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class DashboardSummaryTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-20 15:00:00', 'UTC'));

        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    public function test_empty_month_returns_zeroed_indicators(): void
    {
        $this->actingAsDriver($this->driver)
            ->getJson($this->dashboardUrl())
            ->assertOk()
            ->assertJsonPath('data.period.month', '2026-10')
            ->assertJsonPath('data.period.start', '2026-10-01')
            ->assertJsonPath('data.period.end', '2026-10-31')
            ->assertJsonPath('data.totals.entries_count', 0)
            ->assertJsonPath('data.totals.received_total', '0.00')
            ->assertJsonPath('data.totals.distance_km', '0.000')
            ->assertJsonPath('data.by_platform', []);
    }

    public function test_totals_are_exact_and_reconcilable(): void
    {
        // 0.10 + 0.20 é o caso clássico de erro em ponto flutuante.
        $this->earning(['work_date' => '2026-10-01', 'amount' => '0.10', 'tips' => '0.20', 'platform' => 'uber']);
        $this->earning(['work_date' => '2026-10-01', 'amount' => '100.25', 'tips' => '0.00', 'platform' => 'ninety_nine']);
        $this->earning(['work_date' => '2026-10-31', 'amount' => '200.00', 'tips' => '5.50', 'platform' => 'uber', 'amount_basis' => 'gross']);
        // Fora do mês (limites da competência).
        $this->earning(['work_date' => '2026-09-30', 'amount' => '999.00']);

        $response = $this->actingAsDriver($this->driver)->getJson($this->dashboardUrl())->assertOk();

        $response->assertJsonPath('data.totals.entries_count', 3)
            ->assertJsonPath('data.totals.worked_days', 2)
            ->assertJsonPath('data.totals.amount_total', '300.35')
            ->assertJsonPath('data.totals.tips_total', '5.70')
            ->assertJsonPath('data.totals.received_total', '306.05')
            ->assertJsonPath('data.by_amount_basis.net', '100.35')
            ->assertJsonPath('data.by_amount_basis.gross', '200.00')
            ->assertJsonPath('data.by_platform', [
                ['platform' => 'ninety_nine', 'entries_count' => 1, 'received_total' => '100.25'],
                ['platform' => 'uber', 'entries_count' => 2, 'received_total' => '205.80'],
            ]);
    }

    public function test_operational_totals_are_summed(): void
    {
        $this->earning(['rides_count' => 10, 'distance_km' => '120.5', 'worked_minutes' => 300]);
        $this->earning(['rides_count' => 4, 'distance_km' => '30.25', 'worked_minutes' => 125]);

        $this->actingAsDriver($this->driver)
            ->getJson($this->dashboardUrl())
            ->assertJsonPath('data.totals.rides_count', 14)
            ->assertJsonPath('data.totals.distance_km', '150.750')
            ->assertJsonPath('data.totals.worked_minutes', 425);
    }

    public function test_soft_deleted_earnings_are_excluded(): void
    {
        $this->earning(['amount' => '50.00']);
        $deleted = $this->earning(['amount' => '70.00']);
        $this->asTenantOf($this->driver, fn () => $deleted->delete());

        $this->actingAsDriver($this->driver)
            ->getJson($this->dashboardUrl())
            ->assertJsonPath('data.totals.entries_count', 1)
            ->assertJsonPath('data.totals.amount_total', '50.00');
    }

    public function test_profiles_of_same_tenant_are_kept_separate(): void
    {
        $this->earning(['amount' => '80.00']);

        $this->actingAsDriver($this->driver)
            ->postJson('/api/v1/profiles', ['profile_type' => 'renter'])
            ->assertCreated();

        $renter = $this->profileOf($this->driver, ProfileType::Renter);

        $this->actingAsDriver($this->driver)
            ->getJson("/api/v1/profiles/{$renter->id}/dashboard")
            ->assertOk()
            ->assertJsonPath('data.totals.entries_count', 0);
    }

    public function test_month_parameter_selects_competence(): void
    {
        $this->earning(['work_date' => '2026-02-28', 'amount' => '10.00']);

        $this->actingAsDriver($this->driver)
            ->getJson($this->dashboardUrl().'?month=2026-02')
            ->assertJsonPath('data.period.end', '2026-02-28')
            ->assertJsonPath('data.totals.amount_total', '10.00');
    }

    public function test_operating_costs_and_result_are_included(): void
    {
        $this->earning(['amount' => '500.00', 'tips' => '20.00', 'distance_km' => '200']);
        OperatingExpense::factory()->forProfile($this->profile)->fuel('40')->create([
            'expense_date' => '2026-10-05', 'amount' => '240.00', 'created_by' => $this->driver->id,
        ]);
        OperatingExpense::factory()->forProfile($this->profile)->create([
            'expense_date' => '2026-10-06', 'amount' => '20.00', 'created_by' => $this->driver->id,
        ]);

        // Resultado = 520 − 260 = 260; por km = 260 / 200 = 1,30 (Rota Livre: (ganho − custo) / km).
        $this->actingAsDriver($this->driver)
            ->getJson($this->dashboardUrl())
            ->assertJsonPath('data.costs.amount_total', '260.00')
            ->assertJsonPath('data.costs.fuel_liters', '40.000')
            ->assertJsonPath('data.costs.by_category.0.category', 'fuel')
            ->assertJsonPath('data.results.received_net', '520.00')
            ->assertJsonPath('data.results.operating_result', '260.00')
            ->assertJsonPath('data.results.operating_result_per_km', '1.30');
    }

    private function earning(array $attributes): Earning
    {
        return Earning::factory()->forProfile($this->profile)->create(array_merge([
            'work_date' => '2026-10-10',
            'tips' => '0.00',
            'created_by' => $this->driver->id,
        ], $attributes));
    }

    private function dashboardUrl(): string
    {
        return "/api/v1/profiles/{$this->profile->id}/dashboard";
    }
}
