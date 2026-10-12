<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Identity\Models\User;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * BOLA/IDOR nos endpoints da Sprint 02: custos, parâmetros da Régua, Régua
 * calculada e metas de outro tenant respondem 404, sem efeitos colaterais.
 */
final class Sprint02IsolationTest extends TestCase
{
    use RefreshTestDatabase;

    private User $alice;

    private User $bob;

    private DriverProfile $aliceProfile;

    private OperatingExpense $aliceExpense;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = $this->registerDriver();
        $this->bob = $this->registerDriver();
        $this->aliceProfile = $this->profileOf($this->alice);
        $this->aliceExpense = OperatingExpense::factory()->forProfile($this->aliceProfile)->create([
            'created_by' => $this->alice->id,
        ]);
    }

    public function test_foreign_operating_expense_is_not_reachable(): void
    {
        $base = "/api/v1/profiles/{$this->aliceProfile->id}/operating-expenses";
        $item = "{$base}/{$this->aliceExpense->id}";

        $this->actingAsDriver($this->bob)->getJson($base)->assertNotFound();
        $this->actingAsDriver($this->bob)->getJson($item)->assertNotFound();
        $this->actingAsDriver($this->bob)
            ->putJson($item, ['expense_date' => now()->toDateString(), 'category' => 'toll', 'amount' => '1'])
            ->assertNotFound();
        $this->actingAsDriver($this->bob)->deleteJson($item)->assertNotFound();
        $this->actingAsDriver($this->bob)
            ->postJson($base, ['expense_date' => now()->toDateString(), 'category' => 'toll', 'amount' => '1'])
            ->assertNotFound();

        $this->assertRowsPerTenant('finance.operating_expenses', [[$this->alice, 1], [$this->bob, 0]]);
        $this->asTenantOf($this->alice, fn () => $this->assertDatabaseHas('finance.operating_expenses', ['id' => $this->aliceExpense->id, 'deleted_at' => null]));
    }

    public function test_foreign_settings_goals_and_daily_target_are_not_reachable(): void
    {
        $profile = "/api/v1/profiles/{$this->aliceProfile->id}";

        foreach (['daily-target', 'financial-settings', 'goals'] as $resource) {
            $this->actingAsDriver($this->bob)->getJson("{$profile}/{$resource}")->assertNotFound();
        }

        $this->actingAsDriver($this->bob)->putJson("{$profile}/financial-settings", [
            'desired_income' => '1', 'include_personal_expenses' => false,
            'reserve_percentage' => '0', 'platform_rate' => '0', 'planned_workdays' => 1,
        ])->assertNotFound();
        $this->actingAsDriver($this->bob)->putJson("{$profile}/goals", ['monthly_received' => '1'])->assertNotFound();

        $this->assertRowsPerTenant('finance.financial_settings', [[$this->alice, 0], [$this->bob, 0]]);
        $this->assertRowsPerTenant('finance.financial_goals', [[$this->alice, 0], [$this->bob, 0]]);
    }

    public function test_expense_is_not_reachable_through_other_profile_of_same_tenant(): void
    {
        $this->actingAsDriver($this->alice)->postJson('/api/v1/profiles', ['profile_type' => 'renter'])->assertCreated();
        $renter = $this->profileOf($this->alice, ProfileType::Renter);

        $this->actingAsDriver($this->alice)
            ->getJson("/api/v1/profiles/{$renter->id}/operating-expenses/{$this->aliceExpense->id}")
            ->assertNotFound();
    }

    public function test_account_update_only_affects_own_tenant(): void
    {
        $this->actingAsDriver($this->bob)->putJson('/api/v1/account', [
            'name' => 'Bruno', 'city' => 'Recife', 'platforms' => [], 'timezone' => 'America/Recife',
        ])->assertOk();

        $this->assertNotSame('America/Recife', $this->tenantOf($this->alice)->fresh()->timezone);
        $this->assertSame('America/Recife', $this->tenantOf($this->bob)->fresh()->timezone);
    }
}
