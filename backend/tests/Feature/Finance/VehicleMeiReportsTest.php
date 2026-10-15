<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Finance\Queries\MonthlyReport;
use App\Domain\Finance\Reports\MonthlyReportDocument;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** M08 aluguel, M09 manutenção, M10 veículo, M11 MEI e M12 relatórios. */
final class VehicleMeiReportsTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));
        $this->driver = $this->registerDriver(ProfileType::Owner);
        $this->owner = $this->profileOf($this->driver);
    }

    public function test_vehicle_costs_follow_legacy_formula_and_feed_the_daily_target(): void
    {
        // Cenário C1 do Rota Livre: depreciação (50.000 − 30.000) / 100.000 × 3.000 = 600; total 1.450.
        $this->api()->putJson($this->url($this->owner, 'vehicle'), [
            'display_name' => 'HB20 2022',
            'model_year' => 2022,
            'acquisition_value' => '50000',
            'residual_value' => '30000',
            'depreciation_km' => 100000,
            'current_odometer_km' => '50000',
            'monthly_km' => '3000',
            'ipva_monthly' => '100',
            'insurance_monthly' => '150',
            'fuel_monthly' => '600',
        ])->assertOk()
            ->assertJsonPath('data.costs.depreciation', '600.00')
            ->assertJsonPath('data.costs.total', '1450.00')
            ->assertJsonPath('data.costs.per_day', '48.33')
            ->assertJsonPath('data.costs.per_km', '0.48');

        $this->saveSettings($this->owner, operatingCosts: '999');

        $this->api()->getJson($this->url($this->owner, 'daily-target'))
            ->assertJsonPath('data.sources.operating_costs', 'structured')
            ->assertJsonPath('data.result.components.operating_costs', '1450.00');
    }

    public function test_residual_value_cannot_exceed_acquisition(): void
    {
        $this->api()->putJson($this->url($this->owner, 'vehicle'), [
            'display_name' => 'Carro', 'acquisition_value' => '1000', 'residual_value' => '2000', 'depreciation_km' => 100000,
        ])->assertUnprocessable()->assertJsonValidationErrorFor('residual_value', 'error.fields');
    }

    public function test_maintenance_history_and_alerts(): void
    {
        $this->api()->putJson($this->url($this->owner, 'vehicle'), [
            'display_name' => 'Carro', 'acquisition_value' => '50000', 'residual_value' => '30000',
            'depreciation_km' => 100000, 'current_odometer_km' => '54500',
        ])->assertOk();

        $this->maintenance(['service_type' => 'oil_change', 'odometer_km' => '50000', 'next_service_km' => '55000']);
        $this->maintenance(['service_type' => 'brakes', 'odometer_km' => '40000', 'next_service_km' => '54000', 'cost' => '400']);

        $this->api()->getJson($this->url($this->owner, 'maintenance-records'))
            ->assertOk()
            ->assertJsonCount(2, 'data.records')
            ->assertJsonPath('data.reference_odometer_km', '54500.0')
            ->assertJsonPath('data.total_cost', '650.00')
            ->assertJsonFragment(['service_type' => 'oil_change', 'status' => 'soon', 'remaining_km' => '500.0'])
            ->assertJsonFragment(['service_type' => 'brakes', 'status' => 'overdue']);

        $this->maintenance(['odometer_km' => '60000', 'next_service_km' => '59000'])->assertUnprocessable();
    }

    public function test_rental_is_exclusive_to_renter_and_feeds_the_daily_target(): void
    {
        $this->api()->getJson($this->url($this->owner, 'rental'))->assertForbidden();

        $this->api()->postJson('/api/v1/profiles', ['profile_type' => 'renter'])->assertCreated();
        $renter = $this->profileOf($this->driver, ProfileType::Renter);
        $this->api()->getJson($this->url($renter, 'vehicle'))->assertForbidden();

        // 900 × 4,33 + 40 × 6 × 4,33 + 150 = 3.897 + 1.039,20 + 150 = 5.086,20.
        $this->api()->putJson($this->url($renter, 'rental/settings'), [
            'weekly_amount' => '900', 'workdays_per_week' => 6, 'daily_fuel_estimate' => '40', 'other_monthly_costs' => '150',
        ])->assertOk()
            ->assertJsonPath('data.rent_monthly', '3897.00')
            ->assertJsonPath('data.fuel_monthly', '1039.20')
            ->assertJsonPath('data.total', '5086.20')
            ->assertJsonPath('data.cost_per_workday', '150.00');

        $payment = $this->api()->postJson($this->url($renter, 'rental/payments'), [
            'period_start' => '2026-10-05', 'amount' => '900', 'workdays' => 5, 'paid_at' => '2026-10-05',
        ])->assertCreated()
            ->assertJsonPath('data.period_end', '2026-10-11')
            ->assertJsonPath('data.cost_per_workday', '180.00')
            ->json('data.id');

        $this->api()->getJson($this->url($renter, 'rental'))
            ->assertJsonPath('data.month_paid_total', '900.00')
            ->assertJsonCount(1, 'data.payments');

        $this->saveSettings($renter, operatingCosts: '100');
        $this->api()->getJson($this->url($renter, 'daily-target'))
            ->assertJsonPath('data.result.components.operating_costs', '5086.20');

        $this->api()->getJson($this->url($renter, 'dashboard'))
            ->assertJsonPath('data.vehicle.rental_paid_total', '900.00');

        $this->api()->deleteJson($this->url($renter, "rental/payments/{$payment}"))->assertNoContent();
    }

    public function test_mei_limit_is_configurable_and_das_feeds_the_daily_target(): void
    {
        $this->api()->getJson('/api/v1/mei')
            ->assertJsonPath('data.annual_limit', null)
            ->assertJsonPath('data.summary.limit_used_percent', null);

        $this->api()->putJson('/api/v1/mei/2026-10', [
            'gross_revenue' => '7000', 'das_amount' => '80.90', 'platform_withholding' => '100',
        ])->assertOk()->assertJsonPath('data.net', '6819.10');
        $this->api()->putJson('/api/v1/mei/2026-09', ['gross_revenue' => '1000'])->assertOk();

        $this->api()->putJson('/api/v1/mei/limit', ['annual_limit' => '10000'])->assertOk();
        $this->api()->getJson('/api/v1/mei?year=2026')
            ->assertJsonPath('data.summary.gross_revenue_total', '8000.00')
            ->assertJsonPath('data.summary.limit_used_percent', 80)
            ->assertJsonPath('data.summary.alert', 'warning')
            ->assertJsonPath('data.summary.das_pending_count', 1);

        $this->saveSettings($this->owner, operatingCosts: '0');
        $this->api()->getJson($this->url($this->owner, 'daily-target'))
            ->assertJsonPath('data.sources.taxes', 'structured')
            ->assertJsonPath('data.result.components.taxes', '80.90');

        $this->api()->putJson('/api/v1/mei/2026-13', ['gross_revenue' => '1'])->assertUnprocessable();
    }

    public function test_monthly_report_consolidates_and_compares_with_previous_month(): void
    {
        $this->earning('2026-09-10', '1000.00');
        $this->earning('2026-10-10', '1500.00', rides: 30, km: '300', minutes: 600);
        $this->api()->postJson($this->url($this->owner, 'operating-expenses'), [
            'expense_date' => '2026-10-11', 'category' => 'fuel', 'amount' => '300', 'fuel_liters' => '50',
        ])->assertCreated();

        $report = $this->api()->getJson($this->url($this->owner, 'reports/monthly').'?month=2026-10')->assertOk();

        $report->assertJsonPath('data.results.received_net', '1500.00')
            ->assertJsonPath('data.results.operating_result', '1200.00')
            ->assertJsonPath('data.kpis.received_per_ride', '50.00')
            ->assertJsonPath('data.kpis.received_per_hour', '150.00')
            ->assertJsonPath('data.kpis.received_per_km', '5.00')
            ->assertJsonPath('data.comparison.previous_month', '2026-09')
            ->assertJsonPath('data.comparison.metrics.0.metric', 'received_net')
            ->assertJsonPath('data.comparison.metrics.0.difference', '500.00')
            ->assertJsonPath('data.comparison.metrics.0.percent', 50);

        $csv = $this->api()->get($this->url($this->owner, 'reports/monthly.csv').'?month=2026-10');
        $csv->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $content = $csv->streamedContent();
        $this->assertStringContainsString('Ganhos;"Recebido líquido";1500,00', $content);
        $this->assertStringContainsString('Resultado;"Resultado operacional";1200,00', $content);
        $this->assertStringContainsString('"Custos por categoria";Combustível;300,00', $content);
        $this->assertStringContainsString('Indicadores;"Média por corrida";50,00', $content);
    }

    public function test_monthly_report_pdf_is_generated_on_the_server_for_the_owner_only(): void
    {
        $this->earning('2026-10-10', '1500.00', rides: 30, km: '300', minutes: 600);

        $pdf = $this->api()->get($this->url($this->owner, 'reports/monthly.pdf').'?month=2026-10');
        $pdf->assertOk()
            ->assertHeader('content-type', 'application/pdf')
            ->assertHeader('content-disposition', 'attachment; filename="n1rota-relatorio-2026-10.pdf"');
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());

        $this->api()->get($this->url($this->owner, 'reports/monthly.pdf').'?month=2026-13')->assertUnprocessable();

        // Outro motorista não gera o PDF do perfil alheio.
        $intruder = $this->registerDriver(email: 'intruso@example.com');
        $this->app['auth']->forgetGuards();
        $this->actingAsDriver($intruder)
            ->get($this->url($this->owner, 'reports/monthly.pdf').'?month=2026-10')
            ->assertNotFound();
    }

    public function test_monthly_report_document_is_formatted_in_portuguese(): void
    {
        $this->earning('2026-10-10', '1500.00', rides: 30, km: '300', minutes: 605);
        $data = $this->api()->getJson($this->url($this->owner, 'reports/monthly').'?month=2026-10')->json('data');

        $document = app(MonthlyReportDocument::class)->build($data, $this->owner, MonthPeriod::fromString('2026-10'), 'Ana', CarbonImmutable::parse('2026-10-20 14:30'));

        $this->assertSame('Relatório mensal — Outubro de 2026', $document['title']);
        $this->assertSame('01/10/2026 a 31/10/2026', $document['periodRange']);
        $this->assertSame('20/10/2026 às 14:30', $document['issuedAt']);
        $this->assertSame(['Recebido', 'R$ 1.500,00', 'pos'], $document['kpis'][0]);
        $this->assertSame(['Tempo trabalhado', '10h05'], $document['performance'][2]);
        $this->assertSame('Setembro de 2026', $document['previousLabel']);
        $this->assertSame('+ R$ 1.500,00', $document['comparison'][0][3]);
        $this->assertSame('Carro próprio', $document['profileLabel']);
    }

    private function api(): static
    {
        return $this->actingAsDriver($this->driver);
    }

    private function url(DriverProfile $profile, string $resource): string
    {
        return "/api/v1/profiles/{$profile->id}/{$resource}";
    }

    private function maintenance(array $overrides = []): TestResponse
    {
        return $this->api()->postJson($this->url($this->owner, 'maintenance-records'), array_merge([
            'service_date' => '2026-10-01', 'service_type' => 'oil_change', 'cost' => '250', 'workshop' => 'Oficina Silva',
        ], $overrides));
    }

    private function saveSettings(DriverProfile $profile, string $operatingCosts): void
    {
        $this->api()->putJson($this->url($profile, 'financial-settings'), [
            'desired_income' => '3000',
            'include_personal_expenses' => false,
            'operating_costs_monthly' => $operatingCosts,
            'taxes_monthly' => '75.90',
            'reserve_percentage' => '0',
            'platform_rate' => '22',
            'planned_workdays' => 22,
        ])->assertOk();
    }

    private function earning(string $date, string $amount, int $rides = 0, string $km = '0', int $minutes = 0): void
    {
        Earning::factory()->forProfile($this->owner)->create([
            'work_date' => $date, 'amount' => $amount, 'tips' => '0.00', 'amount_basis' => 'net',
            'rides_count' => $rides, 'distance_km' => $km, 'worked_minutes' => $minutes, 'created_by' => $this->driver->id,
        ]);
    }
}
