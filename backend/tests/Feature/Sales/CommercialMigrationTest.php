<?php

namespace Tests\Feature\Sales;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class CommercialMigrationTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_upgrade_preserves_users_and_all_three_courtesies_and_rollback_refuses_commercial_accounts(): void
    {
        $original = DB::getDefaultConnection();
        $owner = DB::connection(config('n1rota.database.migrations_connection'));
        $this->assertSame('n1rota_test', $owner->getDatabaseName());
        $migration = require database_path('migrations/2026_10_25_000100_add_commercial_activation.php');
        $owner->beginTransaction();
        DB::setDefaultConnection($owner->getName());
        try {
            $owner->statement("set local lock_timeout = '2s'");
            $migration->down();
            $admin = (string) Str::uuid7();
            $owner->table('core.admin_users')->insert(['id' => $admin, 'name' => 'Owner', 'email' => $admin.'@migration.test', 'password' => 'x', 'role' => 'owner']);
            $grants = [];
            foreach ([6, 12, null] as $months) {
                $user = (string) Str::uuid7();
                $tenant = (string) Str::uuid7();
                $owner->table('core.users')->insert(['id' => $user, 'name' => 'Existing', 'email' => $user.'@migration.test', 'password' => 'x', 'email_verified_at' => now()]);
                $owner->table('core.tenants')->insert(['id' => $tenant, 'display_name' => 'Existing']);
                $owner->table('core.tenant_memberships')->insert(['id' => (string) Str::uuid7(), 'user_id' => $user, 'tenant_id' => $tenant, 'role' => 'owner']);
                $grant = $owner->scalar('select admin.grant_courtesy(?, ?, ?, ?, ?)', [$user, $months, $admin, 'Licença existente', now()]);
                $grants[$grant] = (array) $owner->table('evaluation.grants')->where('id', $grant)->first();
            }
            $before = (array) $owner->table('core.users')->where('id', $user)->first();
            $migration->up();
            $after = (array) $owner->table('core.users')->where('id', $user)->first();
            $this->assertFalse($after['commercial_registration']);
            unset($after['commercial_registration']);
            $this->assertSame($before, $after);
            foreach ($grants as $id => $data) {
                $this->assertSame($data, (array) $owner->table('evaluation.grants')->where('id', $id)->first());
            }
            $owner->table('core.users')->where('id', $user)->update(['status' => 'pending_activation', 'commercial_registration' => true]);
            try {
                $migration->down();
                $this->fail('Rollback descartaria cadastros comerciais.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('Rollback recusado', $exception->getMessage());
            }
        } finally {
            $owner->rollBack();
            DB::setDefaultConnection($original);
        }
    }
}
