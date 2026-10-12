<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** M06 (despesas pessoais) e M07 (dívidas e parcelas), com integração à Régua e ao Dashboard. */
final class PersonalExpensesAndDebtsTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        // 15/10/2026 12:00 em São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));
        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    public function test_monthly_view_shows_status_payments_and_summary(): void
    {
        $rent = $this->expense(['amount' => '1000', 'due_day' => 5])->json('data.id');
        $this->expense(['category' => 'utilities', 'subcategory' => 'Luz', 'amount' => '200', 'due_day' => 20]);
        // Pontual de setembro: não aparece em outubro.
        $this->expense(['is_recurring' => false, 'start_month' => '2026-09', 'amount' => '90']);

        $this->api()->postJson($this->expensesUrl()."/{$rent}/payment", ['amount' => '1000.00', 'paid_at' => '2026-10-04'])
            ->assertOk()
            ->assertJsonPath('data.competence', '2026-10');

        $response = $this->api()->getJson($this->expensesUrl())->assertOk()->assertJsonCount(2, 'data');
        $statuses = collect($response->json('data'))->pluck('status', 'subcategory');

        $this->assertSame('paid', $statuses['Aluguel/Prestação']);
        $this->assertSame('pending', $statuses['Luz']);
        $response->assertJsonPath('summary.planned_total', '1200.00')
            ->assertJsonPath('summary.paid_total', '1000.00')
            ->assertJsonPath('summary.pending_total', '200.00');

        // Setembro: 2 recorrentes + a pontual, todas vencidas e sem pagamento.
        $september = $this->api()->getJson($this->expensesUrl().'?month=2026-09')->assertJsonCount(3, 'data');
        $this->assertSame(['overdue'], collect($september->json('data'))->pluck('status')->unique()->values()->all());
        $september->assertJsonPath('summary.overdue_total', '1290.00');

        $this->api()->deleteJson($this->expensesUrl()."/{$rent}/payment")->assertNoContent();
        $this->api()->getJson($this->expensesUrl())->assertJsonPath('summary.paid_total', '0.00');
    }

    public function test_due_day_31_is_clamped_and_end_month_limits_recurrence(): void
    {
        $this->expense(['due_day' => 31, 'start_month' => '2026-01', 'end_month' => '2026-02']);

        $this->api()->getJson($this->expensesUrl().'?month=2026-02')->assertJsonPath('data.0.due_date', '2026-02-28');
        $this->api()->getJson($this->expensesUrl().'?month=2026-03')->assertJsonCount(0, 'data');
    }

    public function test_invalid_expenses_are_rejected(): void
    {
        $this->expense(['subcategory' => 'Luz'])->assertUnprocessable()->assertJsonValidationErrorFor('subcategory', 'error.fields');
        $this->expense(['category' => 'travel'])->assertUnprocessable();
        $this->expense(['is_recurring' => false, 'end_month' => '2026-12'])->assertUnprocessable();
        $this->expense(['due_day' => 32])->assertUnprocessable();
    }

    public function test_debt_generates_installments_and_tracks_payments(): void
    {
        $debt = $this->debt(['installments_count' => 3, 'first_due_date' => '2026-08-31'])
            ->assertCreated()
            ->assertJsonCount(3, 'data.installments')
            ->assertJsonPath('data.installments.1.due_date', '2026-09-30')
            ->assertJsonPath('data.installments.2.due_date', '2026-10-31')
            ->json('data.id');

        // Agosto venceu e não foi pago.
        $this->api()->getJson($this->debtsUrl())
            ->assertJsonPath('data.0.overdue_count', 2)
            ->assertJsonPath('summary.outstanding_balance', '1500.00')
            ->assertJsonPath('summary.month_due_total', '500.00');

        $this->api()->postJson("{$this->debtsUrl()}/{$debt}/installments/1/payment", ['paid_at' => '2026-08-30'])
            ->assertOk()
            ->assertJsonPath('data.paid_count', 1)
            ->assertJsonPath('data.remaining_balance', '1000.00')
            ->assertJsonPath('data.progress_percent', 33)
            ->assertJsonPath('data.installments.0.status', 'paid');

        $this->api()->deleteJson("{$this->debtsUrl()}/{$debt}/installments/1/payment")
            ->assertJsonPath('data.paid_count', 0);
        $this->api()->postJson("{$this->debtsUrl()}/{$debt}/installments/9/payment")->assertNotFound();
    }

    public function test_debt_amounts_cannot_be_edited_after_creation(): void
    {
        $debt = $this->debt()->json('data.id');

        $this->api()->putJson("{$this->debtsUrl()}/{$debt}", ['description' => 'Cartão Nubank', 'creditor' => 'Nubank'])
            ->assertOk()
            ->assertJsonPath('data.creditor', 'Nubank');
        $this->api()->putJson("{$this->debtsUrl()}/{$debt}", ['description' => 'X', 'installment_amount' => '1'])
            ->assertUnprocessable();
    }

    public function test_daily_target_replaces_estimates_with_structured_data_without_double_counting(): void
    {
        $this->saveSettings();

        $estimates = $this->api()->getJson($this->profileUrl('daily-target'))->json('data');
        $this->assertSame('estimate', $estimates['sources']['personal_expenses']);
        $this->assertSame('1500.00', $estimates['result']['components']['personal_expenses']);

        $this->expense(['amount' => '1000']);
        $this->debt(['installments_count' => 10, 'first_due_date' => '2026-10-10', 'total_amount' => '6000']);

        $structured = $this->api()->getJson($this->profileUrl('daily-target'))->json('data');

        $this->assertSame('structured', $structured['sources']['personal_expenses']);
        $this->assertSame('structured', $structured['sources']['debt_installments']);
        // Substitui (1.500 → 1.000; 500 → 500 da parcela do mês), nunca soma; total da dívida não entra.
        $this->assertSame('1000.00', $structured['result']['components']['personal_expenses']);
        $this->assertSame('500.00', $structured['result']['components']['debt_installments']);
        $this->assertSame('6325.90', $structured['result']['monthly_need']);
    }

    public function test_dashboard_final_balance_includes_expenses_and_installments(): void
    {
        $this->expense(['amount' => '300']);
        $this->debt(['installments_count' => 2, 'first_due_date' => '2026-10-05']);

        $this->api()->getJson($this->profileUrl('dashboard'))
            ->assertJsonPath('data.personal_expenses.planned_total', '300.00')
            ->assertJsonPath('data.debts.month_due_total', '500.00')
            ->assertJsonPath('data.results.final_balance', '-800.00');
    }

    private function api(): static
    {
        return $this->actingAsDriver($this->driver);
    }

    private function profileUrl(string $resource): string
    {
        return "/api/v1/profiles/{$this->profile->id}/{$resource}";
    }

    private function expensesUrl(): string
    {
        return $this->profileUrl('personal-expenses');
    }

    private function debtsUrl(): string
    {
        return $this->profileUrl('debts');
    }

    private function expense(array $overrides = []): TestResponse
    {
        return $this->api()->postJson($this->expensesUrl(), array_merge([
            'category' => 'housing',
            'subcategory' => 'Aluguel/Prestação',
            'amount' => '1000',
            'expense_type' => 'fixed',
            'is_recurring' => true,
            'due_day' => 10,
            'start_month' => '2026-01',
        ], $overrides));
    }

    private function debt(array $overrides = []): TestResponse
    {
        return $this->api()->postJson($this->debtsUrl(), array_merge([
            'description' => 'Cartão',
            'creditor' => 'Banco',
            'total_amount' => '1500',
            'installment_amount' => '500',
            'installments_count' => 3,
            'first_due_date' => '2026-10-10',
        ], $overrides));
    }

    private function saveSettings(): void
    {
        $this->api()->putJson($this->profileUrl('financial-settings'), [
            'desired_income' => '3000',
            'include_personal_expenses' => true,
            'personal_expenses_monthly' => '1500',
            'debt_installments_monthly' => '500',
            'operating_costs_monthly' => '1450',
            'taxes_monthly' => '75.90',
            'reserve_percentage' => '10',
            'platform_rate' => '22',
            'planned_workdays' => 22,
        ])->assertOk();
    }
}
