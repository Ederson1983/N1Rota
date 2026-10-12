<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Exceptions\CrossTenantViolation;
use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Camadas 3 e 4 da defesa em profundidade (doc. mestre §5.2): escopo
 * explícito por tenant na aplicação e FKs compostas no banco. As inserções
 * diretas rodam sob o tenant que as faz, para que o RLS (camada 5,
 * RowLevelSecurityTest) não mascare a constraint verificada.
 */
final class TenantScopeGuardTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_query_without_tenant_context_fails_closed(): void
    {
        $this->expectException(TenantContextUnavailable::class);

        Earning::query()->get();
    }

    public function test_create_without_context_and_without_tenant_fails(): void
    {
        $this->expectException(TenantContextUnavailable::class);

        DriverProfile::create(['profile_type' => 'owner']);
    }

    public function test_context_fills_tenant_and_scopes_queries(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->runAsTenantOf($alice, function () use ($alice): void {
            $profiles = DriverProfile::query()->get();

            $this->assertCount(1, $profiles);
            $this->assertSame($this->tenantOf($alice)->id, $profiles->first()->tenant_id);
        });

        $this->runAsTenantOf($bob, function () use ($alice): void {
            $this->assertNull(DriverProfile::query()->find($this->profileOf($alice)->id));
        });
    }

    public function test_creating_record_for_another_tenant_is_blocked(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->expectException(CrossTenantViolation::class);

        $this->runAsTenantOf($bob, function () use ($alice): void {
            $profile = new DriverProfile(['profile_type' => 'renter']);
            $profile->tenant_id = $this->tenantOf($alice)->id;
            $profile->save();
        });
    }

    public function test_tenant_id_is_immutable(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->expectException(CrossTenantViolation::class);

        $this->runAsTenantOf($alice, function () use ($bob): void {
            $profile = DriverProfile::query()->sole();
            $profile->tenant_id = $this->tenantOf($bob)->id;
            $profile->save();
        });
    }

    public function test_run_as_restores_previous_context(): void
    {
        $alice = $this->registerDriver();
        $context = app(TenantContext::class);

        $this->runAsTenantOf($alice, fn () => $this->assertTrue($context->has()));

        $this->assertFalse($context->has());
    }

    public function test_database_rejects_earning_linked_to_profile_of_another_tenant(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/earnings_tenant_id_profile_id_foreign/');

        // Inserção direta, contornando a aplicação: a FK composta precisa barrar.
        $this->asTenantOf($bob, fn () => DB::table('finance.earnings')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantOf($bob)->id,
            'profile_id' => $this->profileOf($alice)->id,
            'work_date' => '2026-10-01',
            'platform' => 'uber',
            'shift' => 'morning',
            'amount' => '100.00',
            'amount_basis' => 'net',
            'created_by' => $bob->id,
        ]));
    }

    public function test_database_rejects_invalid_financial_values(): void
    {
        $alice = $this->registerDriver();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/earnings_amount_positive_check/');

        $this->asTenantOf($alice, fn () => DB::table('finance.earnings')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantOf($alice)->id,
            'profile_id' => $this->profileOf($alice)->id,
            'work_date' => '2026-10-01',
            'platform' => 'uber',
            'shift' => 'morning',
            'amount' => '-10.00',
            'amount_basis' => 'net',
            'created_by' => $alice->id,
        ]));
    }

    public function test_database_enforces_one_profile_per_type_per_tenant(): void
    {
        $alice = $this->registerDriver();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/unique|duplicate|duplicada/i');

        $this->asTenantOf($alice, fn () => DB::table('finance.driver_profiles')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantOf($alice)->id,
            'profile_type' => 'owner',
        ]));
    }

    private function runAsTenantOf(User $user, callable $callback): mixed
    {
        $membership = TenantMembership::query()->where('user_id', $user->id)->sole();

        return app(TenantTransaction::class)->runAs($membership->tenant, $membership, $callback);
    }
}
