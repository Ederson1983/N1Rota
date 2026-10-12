<?php

namespace Tests\Feature\Tenancy;

use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** BOLA/IDOR nos módulos da Sprint 03: tudo de outro tenant responde 404, sem efeito colateral. */
final class Sprint03IsolationTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_foreign_records_of_new_modules_are_not_reachable(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();
        $profile = $this->profileOf($alice);
        $base = "/api/v1/profiles/{$profile->id}";

        $expense = $this->actingAsDriver($alice)->postJson("{$base}/personal-expenses", [
            'category' => 'housing', 'subcategory' => 'IPTU', 'amount' => '100', 'expense_type' => 'fixed',
            'is_recurring' => true, 'due_day' => 10, 'start_month' => now()->format('Y-m'),
        ])->assertCreated()->json('data.id');
        $debt = $this->actingAsDriver($alice)->postJson("{$base}/debts", [
            'description' => 'Cartão', 'total_amount' => '300', 'installment_amount' => '100',
            'installments_count' => 3, 'first_due_date' => now()->toDateString(),
        ])->assertCreated()->json('data.id');
        $maintenance = $this->actingAsDriver($alice)->postJson("{$base}/maintenance-records", [
            'service_date' => now('America/Sao_Paulo')->toDateString(), 'service_type' => 'tires', 'cost' => '800',
        ])->assertCreated()->json('data.id');

        $bobApi = fn () => $this->actingAsDriver($bob);

        $statuses = [];
        foreach (['personal-expenses', 'debts', "debts/{$debt}", 'vehicle', 'maintenance-records', 'reports/monthly', 'reports/monthly.csv'] as $resource) {
            $statuses[$resource] = $bobApi()->getJson("{$base}/{$resource}")->baseResponse->getStatusCode();
        }
        $this->assertSame(array_fill_keys(array_keys($statuses), 404), $statuses, 'Recursos de outro tenant devem responder 404.');

        $bobApi()->postJson("{$base}/personal-expenses/{$expense}/payment")->assertNotFound();
        $bobApi()->deleteJson("{$base}/personal-expenses/{$expense}")->assertNotFound();
        $bobApi()->postJson("{$base}/debts/{$debt}/installments/1/payment")->assertNotFound();
        $bobApi()->deleteJson("{$base}/maintenance-records/{$maintenance}")->assertNotFound();
        $bobApi()->putJson("{$base}/vehicle", [
            'display_name' => 'X', 'acquisition_value' => '1', 'residual_value' => '0', 'depreciation_km' => 100000,
        ])->assertNotFound();

        $this->asTenantOf($alice, fn () => $this->assertDatabaseHas('finance.personal_expenses', ['id' => $expense, 'deleted_at' => null]));
        $this->asTenantOf($alice, fn () => $this->assertDatabaseMissing('finance.personal_expense_payments', ['expense_id' => $expense]));
        $this->asTenantOf($alice, fn () => $this->assertDatabaseHas('finance.debt_installments', ['debt_id' => $debt, 'paid_at' => null]));
        $this->assertRowsPerTenant('vehicle.vehicles', [[$alice, 0], [$bob, 0]]);
    }

    public function test_mei_records_are_per_tenant(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->actingAsDriver($alice)->putJson('/api/v1/mei/2026-01', ['gross_revenue' => '5000'])->assertOk();

        $this->actingAsDriver($bob)->getJson('/api/v1/mei?year=2026')
            ->assertJsonCount(0, 'data.records')
            ->assertJsonPath('data.summary.gross_revenue_total', '0.00');
    }
}
