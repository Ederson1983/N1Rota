<?php

namespace Tests\Feature\Evaluation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class CourtesyMigrationTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_upgrade_preserves_legacy_functions_and_evaluations_and_rollback_never_discards_courtesies(): void
    {
        $connectionName = config('n1rota.database.migrations_connection');
        $owner = DB::connection($connectionName);
        // DDL e fixtures ficam exclusivamente no banco isolado, desfeitos inclusive se houver falha.
        $this->assertSame('n1rota_test', $owner->getDatabaseName());
        $originalDefault = DB::getDefaultConnection();
        $migration = require database_path('migrations/2026_10_23_000100_add_courtesy_licenses_to_evaluation.php');
        $owner->beginTransaction();
        DB::setDefaultConnection($connectionName);

        try {
            $migration->down();
            $adminId = (string) Str::uuid7();
            $userId = (string) Str::uuid7();
            $tenantId = (string) Str::uuid7();
            $email = 'migration-'.Str::lower(Str::random(8)).'@courtesy.test';
            $owner->table('core.admin_users')->insert(['id' => $adminId, 'name' => 'Migration', 'email' => 'admin-'.$email, 'password' => 'x', 'role' => 'owner']);
            $owner->table('core.users')->insert(['id' => $userId, 'name' => 'Existing participant', 'email' => $email, 'password' => 'x', 'email_verified_at' => now()]);
            $owner->table('core.tenants')->insert(['id' => $tenantId, 'display_name' => 'Migration fixture']);
            $owner->table('core.tenant_memberships')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $userId, 'role' => 'owner']);
            $evaluationId = $owner->scalar('select admin.grant_evaluation(?, 15, ?, 5, ?)', [$userId, $adminId, now()]);
            $before = (array) $owner->table('evaluation.grants')->where('id', $evaluationId)->sole();

            $migration->up();
            $after = (array) $owner->table('evaluation.grants')->where('id', $evaluationId)->sole();
            foreach ($before as $key => $value) {
                $this->assertSame($value, $after[$key], $key);
            }
            $this->assertSame('evaluation', $after['kind']);
            $this->assertNull($after['months']);
            $this->assertNotNull($owner->scalar("select to_regprocedure('admin.evaluation_find_account(text,timestamptz)')"));
            $this->assertNotNull($owner->scalar("select to_regprocedure('admin.evaluation_grants(integer,integer,timestamptz)')"));
            $this->assertSame($userId, $owner->selectOne('select * from admin.evaluation_find_account(?, ?)', [$email, now()])->user_id);
            $this->assertContains($evaluationId, array_column($owner->select('select * from admin.evaluation_grants(100, 0, ?)', [now()]), 'id'));
            $this->assertSame('evaluation', $owner->selectOne('select * from admin.license_find_account(?, ?)', [$email, now()])->current_grant_kind);

            // Sem cortesias, o rollback restaura a estrutura original e preserva todos os dados.
            $migration->down();
            $this->assertSame($before, (array) $owner->table('evaluation.grants')->where('id', $evaluationId)->sole());
            $this->assertSame($userId, $owner->selectOne('select * from admin.evaluation_find_account(?, ?)', [$email, now()])->user_id);

            $migration->up();
            $owner->statement('select admin.revoke_evaluation(?, ?, ?, ?)', [$evaluationId, $adminId, 'Fim da avaliacao', now()]);
            $courtesyId = $owner->scalar('select admin.grant_courtesy(?, null, ?, ?, ?)', [$userId, $adminId, 'Parceria permanente', now()]);
            try {
                $migration->down();
                $this->fail('Rollback descartaria uma licenca registrada.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('rollback recusado', $exception->getMessage());
            }
            $this->assertSame('courtesy', $owner->table('evaluation.grants')->where('id', $courtesyId)->sole()->kind);
            $this->assertNotNull($owner->table('evaluation.grants')->where('id', $evaluationId)->first());
        } finally {
            $owner->rollBack();
            DB::setDefaultConnection($originalDefault);
        }
    }
}
