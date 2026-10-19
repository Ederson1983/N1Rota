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
            // Isola a migration histórica da proteção adicionada posteriormente.
            $noticeMigration = require database_path('migrations/2026_10_24_000100_add_courtesy_revocation_notices.php');
            $noticeMigration->down();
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

    public function test_migration_preserves_existing_grants_and_rollback_refuses_discarding_notices(): void
    {
        $migration = require database_path('migrations/2026_10_24_000100_add_courtesy_revocation_notices.php');
        $original = DB::getDefaultConnection();
        $owner = DB::connection(config('n1rota.database.migrations_connection'));
        $this->assertSame('n1rota_test', $owner->getDatabaseName());
        $owner->beginTransaction();
        DB::setDefaultConnection($owner->getName());
        try {
            // Fixtures e DDL na mesma conexão: não aguardar a transação de runtime do teste.
            $owner->statement("set local lock_timeout = '2s'");
            $adminId = (string) Str::uuid7();
            $owner->table('core.admin_users')->insert(['id' => $adminId, 'name' => 'Migration', 'email' => $adminId.'@migration.test', 'password' => 'x', 'role' => 'owner']);
            $grants = [];
            foreach ([6, 12, null] as $months) {
                $userId = (string) Str::uuid7();
                $tenantId = (string) Str::uuid7();
                $owner->table('core.users')->insert(['id' => $userId, 'name' => 'Existing', 'email' => $userId.'@migration.test', 'password' => 'x', 'email_verified_at' => now()]);
                $owner->table('core.tenants')->insert(['id' => $tenantId, 'display_name' => 'Migration fixture']);
                $owner->table('core.tenant_memberships')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $tenantId, 'user_id' => $userId, 'role' => 'owner']);
                $grant = $owner->scalar('select admin.grant_courtesy(?, ?, ?, ?, ?)', [$userId, $months, $adminId, 'Parceria existente', now()]);
                $grants[$grant] = (array) $owner->table('evaluation.grants')->where('id', $grant)->first();
            }
            $migration->down();
            $migration->up();
            foreach ($grants as $id => $before) {
                $this->assertSame($before, (array) $owner->table('evaluation.grants')->where('id', $id)->first());
            }
            $owner->scalar('select admin.request_courtesy_revocation(?, ?, ?, null, ?)', [$grant, $adminId, 'Aviso da parceria', now()]);
            try {
                $migration->down();
                $this->fail('O rollback descartaria o histórico.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('rollback recusado', $exception->getMessage());
            }
        } finally {
            $owner->rollBack();
            DB::setDefaultConnection($original);
        }
    }
}
