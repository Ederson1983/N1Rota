<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\OperatingExpenseCategory;
use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Seguro do veículo como custo operacional: cada registro é um pagamento
 * (entra uma vez no mês da data); o equivalente mensal é só referência.
 */
final class VehicleInsuranceExpenseTest extends TestCase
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

    public function test_monthly_insurance_equivalent_is_the_payment_itself(): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload(['amount' => '210.00', 'insurance_period' => 'monthly']))
            ->assertCreated()
            ->assertJsonPath('data.category', 'vehicle_insurance')
            ->assertJsonPath('data.insurance_period', 'monthly')
            ->assertJsonPath('data.installments_count', null)
            ->assertJsonPath('data.insurance.cycle_total', '210.00')
            ->assertJsonPath('data.insurance.monthly_equivalent', '210.00')
            ->assertJsonPath('data.insurance.remaining_installments', null);
    }

    public function test_annual_insurance_paid_upfront_counts_once_and_shows_monthly_reference(): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload(['amount' => '2400.00', 'insurance_period' => 'annual']))
            ->assertCreated()
            ->assertJsonPath('data.insurance.cycle_total', '2400.00')
            ->assertJsonPath('data.insurance.monthly_equivalent', '200.00');

        // Desembolso: R$ 2.400,00 uma única vez no mês do pagamento; o rateio não é somado.
        $this->actingAsDriver($this->driver)->getJson($this->dashboardUrl('2026-10'))->assertOk()
            ->assertJsonPath('data.costs.entries_count', 1)
            ->assertJsonPath('data.costs.amount_total', '2400.00')
            ->assertJsonPath('data.costs.by_category', [
                ['category' => 'vehicle_insurance', 'entries_count' => 1, 'amount_total' => '2400.00'],
            ])
            ->assertJsonPath('data.results.work_costs_total', '2400.00');

        // Exportação CSV: categoria própria, valor pago uma única vez, sem o equivalente mensal.
        $csv = $this->actingAsDriver($this->driver)
            ->get("/api/v1/profiles/{$this->profile->id}/reports/monthly.csv?month=2026-10")
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('"Custos por categoria";"Seguro do Veículo";2400,00', $csv);
        $this->assertStringNotContainsString('200,00', $csv);

        // E nada aparece nos meses seguintes (nenhum lançamento automático).
        $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00:00', 'UTC'));
        $this->actingAsDriver($this->driver)->getJson($this->dashboardUrl('2026-11'))->assertOk()
            ->assertJsonPath('data.costs.amount_total', '0.00');
    }

    public function test_installment_counts_only_the_amount_paid(): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload([
                'amount' => '240.00', 'insurance_period' => 'annual',
                'installment_number' => 3, 'installments_count' => 10,
            ]))
            ->assertCreated()
            ->assertJsonPath('data.installment_number', 3)
            ->assertJsonPath('data.installments_count', 10)
            ->assertJsonPath('data.insurance.cycle_total', '2400.00')
            ->assertJsonPath('data.insurance.monthly_equivalent', '200.00')
            ->assertJsonPath('data.insurance.remaining_installments', 7);

        // Só a parcela paga entra no mês, nunca o valor integral junto com ela.
        $this->actingAsDriver($this->driver)->getJson($this->dashboardUrl('2026-10'))->assertOk()
            ->assertJsonPath('data.costs.amount_total', '240.00');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): array
    {
        return [
            'seguro sem periodicidade' => [['insurance_period' => null], 'insurance_period'],
            'periodicidade inválida' => [['insurance_period' => 'weekly'], 'insurance_period'],
            'periodicidade fora do seguro' => [['category' => 'toll', 'insurance_period' => 'monthly'], 'insurance_period'],
            'parcelas no seguro mensal' => [['insurance_period' => 'monthly', 'installment_number' => 1, 'installments_count' => 2], 'installments_count'],
            'parcela maior que o total' => [['insurance_period' => 'annual', 'installment_number' => 5, 'installments_count' => 4], 'installment_number'],
            'só o total de parcelas' => [['insurance_period' => 'annual', 'installments_count' => 4], 'installment_number'],
            'parcelamento acima de 12' => [['insurance_period' => 'annual', 'installment_number' => 1, 'installments_count' => 13], 'installments_count'],
            'litros no seguro' => [['insurance_period' => 'monthly', 'fuel_liters' => '10'], 'fuel_liters'],
        ];
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_insurance_is_rejected(array $override, string $field): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload($override))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor($field, 'error.fields');

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseCount('finance.operating_expenses', 0));
    }

    public function test_changing_category_clears_insurance_fields_and_old_other_records_stay(): void
    {
        $other = $this->asTenantOf($this->driver, fn () => OperatingExpense::factory()->forProfile($this->profile)->create([
            'category' => OperatingExpenseCategory::Other, 'description' => 'Seguro (lançado antes)', 'created_by' => $this->driver->id,
        ]));

        $id = $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload(['insurance_period' => 'annual', 'installment_number' => 1, 'installments_count' => 4]))
            ->assertCreated()->json('data.id');

        $this->actingAsDriver($this->driver)
            ->putJson("{$this->url()}/{$id}", $this->payload(['category' => 'other', 'insurance_period' => null]))
            ->assertOk()
            ->assertJsonPath('data.insurance_period', null)
            ->assertJsonPath('data.installments_count', null)
            ->assertJsonPath('data.insurance', null);

        // Registro antigo em "Outros" continua exatamente como estava (sem migração automática).
        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseHas('finance.operating_expenses', [
            'id' => $other->id, 'category' => 'other', 'insurance_period' => null,
        ]));
    }

    public function test_renter_profile_can_also_register_insurance(): void
    {
        $renterDriver = $this->registerDriver(ProfileType::Renter);
        $renter = $this->profileOf($renterDriver, ProfileType::Renter);

        $this->actingAsDriver($renterDriver)
            ->postJson("/api/v1/profiles/{$renter->id}/operating-expenses", $this->payload(['insurance_period' => 'monthly']))
            ->assertCreated()
            ->assertJsonPath('data.category', 'vehicle_insurance');
    }

    public function test_insurance_payment_does_not_change_the_daily_target_need(): void
    {
        $this->actingAsDriver($this->driver)->putJson("/api/v1/profiles/{$this->profile->id}/financial-settings", [
            'month' => '2026-10', 'desired_income' => '3000', 'include_personal_expenses' => false,
            'operating_costs_monthly' => '1000', 'reserve_percentage' => '0', 'platform_rate' => '0', 'planned_workdays' => 20,
        ])->assertOk();
        $before = $this->actingAsDriver($this->driver)->getJson("/api/v1/profiles/{$this->profile->id}/daily-target?month=2026-10")
            ->assertOk()->json('data.result.monthly_need');

        $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload(['amount' => '2400.00', 'insurance_period' => 'annual']))->assertCreated();

        // A Meta do Dia planeja pelo "Seguro por mês" do veículo, não pelos pagamentos.
        $this->actingAsDriver($this->driver)->getJson("/api/v1/profiles/{$this->profile->id}/daily-target?month=2026-10")
            ->assertOk()->assertJsonPath('data.result.monthly_need', $before);
    }

    public function test_other_driver_cannot_read_or_change_insurance(): void
    {
        $id = $this->actingAsDriver($this->driver)
            ->postJson($this->url(), $this->payload(['insurance_period' => 'monthly']))->assertCreated()->json('data.id');

        $intruder = $this->registerDriver();
        $this->actingAsDriver($intruder)->getJson($this->url())->assertNotFound();
        $this->actingAsDriver($intruder)->putJson("{$this->url()}/{$id}", $this->payload(['insurance_period' => 'monthly', 'amount' => '1.00']))->assertNotFound();
        $this->actingAsDriver($intruder)->deleteJson("{$this->url()}/{$id}")->assertNotFound();

        $this->asTenantOf($this->driver, fn () => $this->assertDatabaseHas('finance.operating_expenses', ['id' => $id, 'amount' => '12.40', 'deleted_at' => null]));
    }

    private function url(): string
    {
        return "/api/v1/profiles/{$this->profile->id}/operating-expenses";
    }

    private function dashboardUrl(string $month): string
    {
        return "/api/v1/profiles/{$this->profile->id}/dashboard?month={$month}";
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'expense_date' => '2026-10-15',
            'category' => 'vehicle_insurance',
            'amount' => '12.40',
            'insurance_period' => 'annual',
        ], $overrides);
    }
}
