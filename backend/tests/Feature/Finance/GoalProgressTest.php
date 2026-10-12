<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class GoalProgressTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        // Quinta-feira, 15/10/2026 12:00 em São Paulo. Semana: 12/10 (seg) a 18/10 (dom).
        $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));

        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    public function test_goals_are_saved_and_monthly_progress_is_computed(): void
    {
        $this->earning('2026-10-02', '1000.00', '20.00', rides: 30, km: '300', minutes: 600);
        $this->earning('2026-10-15', '200.00', rides: 10, km: '100', minutes: 240);
        OperatingExpense::factory()->forProfile($this->profile)->create([
            'expense_date' => '2026-10-03', 'amount' => '220.00', 'created_by' => $this->driver->id,
        ]);

        $response = $this->saveGoals([
            'monthly_received' => '6000',
            'monthly_operating_result' => '5000',
            'monthly_distance_km' => '3000',
            'monthly_rides' => 400,
            'monthly_worked_minutes' => 12000,
            'monthly_savings' => '500',
            'weekly_received' => '1000',
            'daily_received' => '180',
        ])->assertOk();

        $month = collect($response->json('data.monthly'))->keyBy('metric');

        $this->assertSame('1220.00', $month['received']['actual']);
        $this->assertSame(20, $month['received']['progress_percent']);
        // Resultado = recebido − custos operacionais: 1.220 − 220.
        $this->assertSame('1000.00', $month['operating_result']['actual']);
        $this->assertSame('400.000', $month['distance_km']['actual']);
        $this->assertSame(13, $month['distance_km']['progress_percent']);
        $this->assertSame('40', $month['rides']['actual']);
        $this->assertSame('840', $month['worked_minutes']['actual']);
        // Economia exige o módulo de despesas pessoais (F2): sem valor fictício.
        $this->assertNull($month['savings']['actual']);
        $this->assertSame('requires_personal_expenses_module', $month['savings']['unavailable_reason']);

        $response->assertJsonPath('data.month', '2026-10')
            ->assertJsonPath('data.week.start', '2026-10-12')
            ->assertJsonPath('data.week.actual', '200.00')
            ->assertJsonPath('data.week.progress_percent', 20)
            ->assertJsonPath('data.today.actual', '200.00')
            ->assertJsonPath('data.today.progress_percent', 111)
            ->assertJsonCount(7, 'data.week_days')
            ->assertJsonPath('data.week_days.3.date', '2026-10-15')
            ->assertJsonPath('data.week_days.3.is_today', true)
            ->assertJsonPath('data.week_days.3.met_daily_goal', true)
            ->assertJsonCount(4, 'data.recent_weeks')
            ->assertJsonPath('data.recent_weeks.0.start', '2026-09-21');
    }

    public function test_gross_revenue_needs_platform_rate_and_gross_entries_are_not_counted_as_net(): void
    {
        $this->earning('2026-10-05', '100.00');
        $this->earning('2026-10-06', '200.00', basis: 'gross');
        $this->saveGoals(['monthly_gross_revenue' => '8000']);

        $month = collect($this->goals()->json('data.monthly'))->keyBy('metric');

        $this->assertSame('100.00', $month['received']['actual']);
        $this->assertNull($month['gross_revenue']['actual']);
        $this->assertSame('platform_rate_not_configured', $month['gross_revenue']['unavailable_reason']);
        $this->goals()->assertJsonPath('data.unconverted_gross_amount', '200.00');

        $this->configurePlatformRate('20');
        $month = collect($this->goals()->json('data.monthly'))->keyBy('metric');

        // Recebido: 100 + 200 × 0,8 = 260. Bruto: 200 + 100 / 0,8 = 325.
        $this->assertSame('260.00', $month['received']['actual']);
        $this->assertSame('325.00', $month['gross_revenue']['actual']);
    }

    public function test_goals_are_versioned_by_month_and_inherited(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00:00', 'UTC'));
        $this->saveGoals(['month' => '2026-10', 'monthly_received' => '6000']);

        $this->goals()->assertJsonPath('data.effective_from', '2026-10')
            ->assertJsonPath('data.targets.monthly_received', '6000.00');

        $this->saveGoals(['monthly_received' => '7000']);
        $this->goals('2026-10')->assertJsonPath('data.targets.monthly_received', '6000.00');
        $this->goals()->assertJsonPath('data.targets.monthly_received', '7000.00');
    }

    public function test_cleared_goal_is_stored_as_undefined(): void
    {
        $this->saveGoals(['monthly_received' => '6000']);
        $this->saveGoals(['monthly_received' => null])
            ->assertJsonPath('data.targets.monthly_received', null);
    }

    public function test_invalid_goal_values_are_rejected(): void
    {
        $this->saveGoals(['monthly_received' => '0'])->assertUnprocessable();
        $this->saveGoals(['monthly_rides' => 2.5])->assertUnprocessable();
        $this->saveGoals(['monthly_distance_km' => '-1'])->assertUnprocessable();
    }

    private function goals(?string $month = null): TestResponse
    {
        $url = "/api/v1/profiles/{$this->profile->id}/goals";

        return $this->actingAsDriver($this->driver)->getJson($month === null ? $url : "{$url}?month={$month}");
    }

    private function saveGoals(array $targets): TestResponse
    {
        return $this->actingAsDriver($this->driver)->putJson("/api/v1/profiles/{$this->profile->id}/goals", $targets);
    }

    private function configurePlatformRate(string $rate): void
    {
        $this->actingAsDriver($this->driver)->putJson("/api/v1/profiles/{$this->profile->id}/financial-settings", [
            'desired_income' => '3000',
            'include_personal_expenses' => false,
            'reserve_percentage' => '0',
            'platform_rate' => $rate,
            'planned_workdays' => 22,
        ])->assertOk();
    }

    private function earning(
        string $date,
        string $amount,
        string $tips = '0.00',
        string $basis = 'net',
        int $rides = 0,
        string $km = '0',
        int $minutes = 0,
    ): void {
        Earning::factory()->forProfile($this->profile)->create([
            'work_date' => $date,
            'amount' => $amount,
            'tips' => $tips,
            'amount_basis' => $basis,
            'rides_count' => $rides,
            'distance_km' => $km,
            'worked_minutes' => $minutes,
            'created_by' => $this->driver->id,
        ]);
    }
}
