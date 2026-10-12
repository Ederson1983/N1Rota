<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\RlsAudit;
use App\Domain\Tenancy\Database\TenantTransaction;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Camada 5 da defesa em profundidade (ADR-0007): Row-Level Security no
 * PostgreSQL, exercitado com a role de runtime real e SQL direto — sem os
 * escopos do Eloquent —, como faria um bug ou uma injeção na aplicação.
 */
final class RowLevelSecurityTest extends TestCase
{
    use RefreshTestDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = $this->registerDriver();
        $this->bob = $this->registerDriver();
        $this->insertEarning($this->alice, '111.00');
        $this->insertEarning($this->bob, '222.00');
    }

    public function test_suite_runs_with_the_restricted_runtime_role(): void
    {
        $role = DB::selectOne('select current_user as name, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

        $this->assertSame(config('database.connections.pgsql.username'), $role->name);
        $this->assertNotSame(config('database.connections.pgsql_migrations.username'), $role->name);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
        $this->assertSame([], app(RlsAudit::class)->run()['problems']);
    }

    public function test_without_tenant_context_no_tenant_row_is_visible(): void
    {
        $this->assertSame(0, $this->visibleRows('finance.earnings'));
        $this->assertSame(0, $this->visibleRows('finance.driver_profiles'));
    }

    public function test_tenant_context_reveals_only_own_rows(): void
    {
        $amounts = $this->asTenantOf($this->alice, fn () => DB::table('finance.earnings')->pluck('amount')->all());

        $this->assertSame(['111.00'], $amounts);
        $this->assertSame(1, $this->asTenantOf($this->bob, fn () => $this->visibleRows('finance.earnings')));
    }

    public function test_insert_into_another_tenant_is_rejected_by_the_database(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/row-level security/');

        // Contexto de Alice, linha de Bob (tenant e perfil coerentes entre si).
        $this->asTenantOf($this->alice, fn () => DB::table('finance.earnings')->insert(
            $this->earningRow($this->bob, '999.00'),
        ));
    }

    public function test_update_and_delete_do_not_reach_another_tenant(): void
    {
        $bobTenant = $this->tenantOf($this->bob)->id;

        [$updated, $deleted] = $this->asTenantOf($this->alice, fn () => [
            DB::table('finance.earnings')->where('tenant_id', $bobTenant)->update(['amount' => '1.00']),
            DB::table('finance.earnings')->where('tenant_id', $bobTenant)->delete(),
        ]);

        $this->assertSame(0, $updated);
        $this->assertSame(0, $deleted);
        $this->assertSame(['222.00'], $this->asTenantOf($this->bob, fn () => DB::table('finance.earnings')->pluck('amount')->all()));
    }

    public function test_moving_a_row_to_another_tenant_is_rejected(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessageMatches('/row-level security/');

        $this->asTenantOf($this->alice, fn () => DB::table('finance.earnings')
            ->update(['tenant_id' => $this->tenantOf($this->bob)->id]));
    }

    public function test_tenant_setting_does_not_outlive_the_transaction_on_a_reused_connection(): void
    {
        $transaction = app(TenantTransaction::class);

        $transaction->run($this->tenantOf($this->alice)->id, function () use ($transaction): void {
            $this->assertSame(1, $this->visibleRows('finance.earnings'));

            // Aninhado (job dentro de requisição): o tenant interno não vaza para o externo.
            $transaction->run($this->tenantOf($this->bob)->id, fn () => $this->assertSame(['222.00'], DB::table('finance.earnings')->pluck('amount')->all()));
            $this->assertSame(['111.00'], DB::table('finance.earnings')->pluck('amount')->all());
        });

        // Mesma conexão física, sem contexto: nada visível.
        $this->assertSame('', $transaction->currentTenantId());
        $this->assertSame(0, $this->visibleRows('finance.earnings'));
    }

    public function test_http_request_does_not_leave_tenant_on_the_connection(): void
    {
        $profile = $this->profileOf($this->alice);

        $this->actingAsDriver($this->alice)
            ->getJson("/api/v1/profiles/{$profile->id}/earnings")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $this->assertSame('', app(TenantTransaction::class)->currentTenantId());
        $this->assertSame(0, $this->visibleRows('finance.earnings'));
    }

    public function test_failed_request_rolls_back_its_writes(): void
    {
        $transaction = app(TenantTransaction::class);

        $result = $transaction->run(
            $this->tenantOf($this->alice)->id,
            function (): string {
                DB::table('finance.earnings')->insert($this->earningRow($this->alice, '5.00', '2026-10-02'));

                return 'falhou';
            },
            fn (string $result) => $result !== 'falhou',
        );

        $this->assertSame('falhou', $result);
        $this->assertSame(1, $this->asTenantOf($this->alice, fn () => $this->visibleRows('finance.earnings')));
    }

    public function test_runtime_role_cannot_disable_rls_or_read_migrations(): void
    {
        foreach ([
            'alter table finance.earnings disable row level security',
            'select count(*) from public.migrations',
            'set role '.config('database.connections.pgsql_migrations.username'),
        ] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("A role de runtime executou: {$statement}");
            } catch (QueryException $exception) {
                $this->assertMatchesRegularExpression('/permission denied|must be owner|insufficient privilege/i', $exception->getMessage());
            }
        }
    }

    public function test_every_tenant_table_has_forced_policy(): void
    {
        $report = app(RlsAudit::class)->run();

        $this->assertGreaterThanOrEqual(14, count($report['tables']));
        foreach ($report['tables'] as $table) {
            $this->assertTrue($table['enabled'] && $table['forced'] && $table['has_policy'], $table['table']);
        }
    }

    private function visibleRows(string $table): int
    {
        return (int) DB::scalar("select count(*) from {$table}");
    }

    private function insertEarning(User $user, string $amount): void
    {
        $this->asTenantOf($user, fn () => DB::table('finance.earnings')->insert($this->earningRow($user, $amount)));
    }

    /** @return array<string, string> */
    private function earningRow(User $user, string $amount, string $date = '2026-10-01'): array
    {
        return [
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenantOf($user)->id,
            'profile_id' => $this->profileOf($user, ProfileType::Owner)->id,
            'work_date' => $date,
            'platform' => 'uber',
            'shift' => 'morning',
            'amount' => $amount,
            'amount_basis' => 'net',
            'created_by' => $user->id,
        ];
    }
}
