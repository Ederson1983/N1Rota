<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Régua do Dia de ponta a ponta: parâmetros versionados por competência,
 * ganhos persistidos e "hoje" no fuso do tenant.
 */
final class DailyTargetApiTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        // 02/10/2026 12:00 em São Paulo (cenário C1 da auditoria).
        $this->travelTo(CarbonImmutable::parse('2026-10-02 15:00:00', 'UTC'));

        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    public function test_unconfigured_profile_reports_state_without_fictitious_values(): void
    {
        $this->actingAsDriver($this->driver)
            ->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.result', null)
            ->assertJsonPath('data.settings', null);
    }

    public function test_scenario_c1_end_to_end_with_persisted_data(): void
    {
        $this->saveSettings()->assertOk()->assertJsonPath('data.effective_from', '2026-10');
        $this->earning('2026-10-01', '250.00', '10.00');
        $this->earning('2026-10-02', '300.00');
        $this->earning('2026-10-02', '50.00');

        $this->actingAsDriver($this->driver)
            ->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.result.policy_version', 'regua-v1')
            ->assertJsonPath('data.result.monthly_need', '6825.90')
            ->assertJsonPath('data.result.monthly_gross_equivalent', '8751.15')
            ->assertJsonPath('data.result.base_daily_target', '310.27')
            ->assertJsonPath('data.result.received_before_today', '260.00')
            ->assertJsonPath('data.result.received_today', '350.00')
            ->assertJsonPath('data.result.worked_days_before_today', 1)
            ->assertJsonPath('data.result.remaining_planned_days', 21)
            ->assertJsonPath('data.result.adjusted_daily_target', '312.66')
            ->assertJsonPath('data.result.status', 'met_today');
    }

    public function test_gross_entries_are_converted_with_the_configured_rate(): void
    {
        $this->saveSettings();
        // 100 bruto com taxa de 22% → 78,00 recebidos.
        $this->earning('2026-10-01', '100.00', '0.00', 'gross');

        $this->actingAsDriver($this->driver)
            ->getJson($this->url())
            ->assertJsonPath('data.result.received_before_today', '78.00')
            ->assertJsonPath('data.result.gross_converted_month', '78.00');
    }

    public function test_retroactive_entry_changes_today_adjusted_target(): void
    {
        $this->saveSettings();

        $before = $this->actingAsDriver($this->driver)->getJson($this->url())->json('data.result.adjusted_daily_target');

        $this->actingAsDriver($this->driver)
            ->postJson("/api/v1/profiles/{$this->profile->id}/earnings", [
                'work_date' => '2026-10-01',
                'platform' => 'uber',
                'shift' => 'night',
                'amount' => '400.00',
                'amount_basis' => 'net',
            ])
            ->assertCreated();

        $after = $this->actingAsDriver($this->driver)->getJson($this->url())->json('data.result');

        // Sem ganhos: 6.825,90 / 22 = 310,27. Após 400 em 01/10: 6.425,90 / 21 = 305,995… → 306,00.
        $this->assertSame('310.27', $before);
        $this->assertSame('306.00', $after['adjusted_daily_target']);
        $this->assertSame(1, $after['worked_days_before_today']);
    }

    public function test_settings_are_versioned_by_month(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-10 15:00:00', 'UTC'));

        $this->saveSettings(['month' => '2026-10', 'desired_income' => '3000']);
        $this->saveSettings(['month' => '2026-11', 'desired_income' => '4000']);

        $this->actingAsDriver($this->driver)
            ->getJson($this->url('2026-10'))
            ->assertJsonPath('data.settings.desired_income', '3000.00')
            ->assertJsonPath('data.result.status', 'month_closed');

        $this->actingAsDriver($this->driver)
            ->getJson($this->url('2026-11'))
            ->assertJsonPath('data.settings.desired_income', '4000.00');

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseCount('finance.financial_settings', 2));
    }

    public function test_settings_of_owner_and_renter_profiles_are_independent(): void
    {
        $this->saveSettings(['desired_income' => '3000']);

        $this->actingAsDriver($this->driver)
            ->postJson('/api/v1/profiles', ['profile_type' => 'renter'])
            ->assertCreated();
        $renter = $this->profileOf($this->driver, ProfileType::Renter);

        // Corrige o vazamento L14 do Rota Livre: o perfil novo não herda a configuração.
        $this->actingAsDriver($this->driver)
            ->getJson("/api/v1/profiles/{$renter->id}/daily-target")
            ->assertJsonPath('data.configured', false);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidSettings(): array
    {
        return [
            'taxa 100%' => [['platform_rate' => '100'], 'platform_rate'],
            'taxa negativa' => [['platform_rate' => '-1'], 'platform_rate'],
            'reserva acima de 100%' => [['reserve_percentage' => '101'], 'reserve_percentage'],
            'zero dias' => [['planned_workdays' => 0], 'planned_workdays'],
            '32 dias' => [['planned_workdays' => 32], 'planned_workdays'],
            'renda negativa' => [['desired_income' => '-1'], 'desired_income'],
            'mês futuro' => [['month' => '2026-11'], 'month'],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function test_invalid_settings_are_rejected(array $override, string $field): void
    {
        $this->saveSettings($override)
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor($field, 'error.fields');
    }

    public function test_zero_values_are_accepted(): void
    {
        $this->saveSettings(['reserve_percentage' => '0', 'platform_rate' => '0', 'taxes_monthly' => '0'])
            ->assertOk()
            ->assertJsonPath('data.platform_rate', '0.00');
    }

    public function test_future_month_is_rejected(): void
    {
        $this->actingAsDriver($this->driver)
            ->getJson($this->url('2026-11'))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('month', 'error.fields');
    }

    private function url(?string $month = null): string
    {
        $url = "/api/v1/profiles/{$this->profile->id}/daily-target";

        return $month === null ? $url : "{$url}?month={$month}";
    }

    private function saveSettings(array $overrides = []): TestResponse
    {
        return $this->actingAsDriver($this->driver)->putJson(
            "/api/v1/profiles/{$this->profile->id}/financial-settings",
            array_merge([
                'desired_income' => '3000',
                'include_personal_expenses' => true,
                'personal_expenses_monthly' => '1500',
                'debt_installments_monthly' => '500',
                'operating_costs_monthly' => '1450',
                'taxes_monthly' => '75.90',
                'reserve_percentage' => '10',
                'platform_rate' => '22',
                'planned_workdays' => 22,
            ], $overrides),
        );
    }

    private function earning(string $date, string $amount, string $tips = '0.00', string $basis = 'net'): void
    {
        Earning::factory()->forProfile($this->profile)->create([
            'work_date' => $date,
            'amount' => $amount,
            'tips' => $tips,
            'amount_basis' => $basis,
            'created_by' => $this->driver->id,
        ]);
    }
}
