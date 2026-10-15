<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Painel Nissitech: autenticação própria, menor privilégio, nenhum dado
 * financeiro dos motoristas e auditoria de toda operação.
 */
final class AdminPanelTest extends TestCase
{
    use RefreshTestDatabase;

    private const PASSWORD = 'senhaDoPainel2026!';

    private AdminUser $viewer;

    private AdminUser $manager;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->viewer = AdminUser::create(['name' => 'Vera', 'email' => 'vera@nissitech.test', 'password' => self::PASSWORD, 'role' => AdminRole::Viewer]);
        $this->manager = AdminUser::create(['name' => 'Mário', 'email' => 'mario@nissitech.test', 'password' => self::PASSWORD, 'role' => AdminRole::Manager]);
        $this->driver = $this->registerDriver(email: 'ana.motorista@example.com');
    }

    public function test_admin_logs_in_with_generic_errors_and_audit(): void
    {
        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => 'vera@nissitech.test', 'password' => 'errada'])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'E-mail ou senha incorretos.');
        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => 'ninguem@nissitech.test', 'password' => 'errada'])
            ->assertJsonPath('error.fields.email.0', 'E-mail ou senha incorretos.');

        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => 'VERA@nissitech.test', 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.role', 'viewer')
            ->assertJsonPath('data.can_manage_accounts', false);

        $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk()->assertJsonPath('data.email', 'vera@nissitech.test');
        $this->assertSame(
            ['admin.login', 'admin.login_failed', 'admin.login_failed'],
            DB::table('core.admin_audit_log')->orderByDesc('created_at')->orderByDesc('id')->pluck('action')->all(),
        );
    }

    public function test_driver_and_admin_sessions_do_not_cross(): void
    {
        $this->actingAsDriver($this->driver)->getJson('/api/v1/admin/accounts')->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
        $this->asAdmin($this->viewer)->getJson('/api/v1/me')->assertUnauthorized();
        $this->asAdmin($this->viewer)->getJson("/api/v1/profiles/{$this->profileOf($this->driver)->id}/earnings")->assertUnauthorized();
    }

    public function test_accounts_list_shows_commercial_data_only_with_filters_and_pagination(): void
    {
        $this->registerDriver(email: 'bruno.motorista@example.com');

        $response = $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.per_page', 20);
        $this->assertSame(
            ['id', 'name', 'email', 'status', 'email_verified', 'created_at', 'subscription', 'origin', 'open_privacy_requests', 'deletion_requested'],
            array_keys($response->json('data.0')),
        );
        $this->assertSame('none', $response->json('data.0.subscription.status'));

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?search=bruno')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.email', 'bruno.motorista@example.com');
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?search=%25')->assertJsonPath('meta.total', 0);
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?status=suspended')->assertJsonPath('meta.total', 0);
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?subscription=active')->assertJsonPath('meta.total', 0);
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?status=qualquer')->assertUnprocessable();
    }

    public function test_account_detail_is_audited_and_has_no_financial_records(): void
    {
        $this->asAdmin($this->viewer)->getJson("/api/v1/admin/accounts/{$this->driver->id}")
            ->assertOk()
            ->assertJsonPath('data.email', 'ana.motorista@example.com')
            ->assertJsonPath('data.history', [])
            ->assertJsonMissingPath('data.earnings')
            ->assertJsonMissingPath('data.profiles');

        $this->assertDatabaseHas('core.admin_audit_log', [
            'admin_user_id' => $this->viewer->id,
            'action' => 'admin.account_viewed',
            'target_id' => $this->driver->id,
        ]);
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts/'.fake()->uuid())->assertNotFound();
    }

    public function test_only_managers_suspend_accounts_and_the_driver_loses_access(): void
    {
        $this->asAdmin($this->viewer)
            ->putJson("/api/v1/admin/accounts/{$this->driver->id}/status", ['status' => 'suspended', 'reason' => 'Teste de permissão'])
            ->assertForbidden();

        $this->asAdmin($this->manager)
            ->putJson("/api/v1/admin/accounts/{$this->driver->id}/status", ['status' => 'suspended', 'reason' => 'x'])
            ->assertUnprocessable();
        $this->asAdmin($this->manager)
            ->putJson("/api/v1/admin/accounts/{$this->driver->id}/status", ['status' => 'suspended', 'reason' => 'Uso indevido reportado'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended');

        $this->assertSame(UserStatus::Suspended, $this->driver->fresh()->status);
        $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.account_status_changed', 'target_id' => $this->driver->id]);

        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
        $this->actingAsDriver($this->driver->fresh())->getJson('/api/v1/me')->assertJsonPath('error.code', 'session_invalid');
    }

    public function test_billing_indicators_exclude_simulated_payments_from_totals(): void
    {
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/billing')
            ->assertOk()
            ->assertJsonPath('data.indicators.accounts', 1)
            ->assertJsonPath('data.indicators.payments_since.succeeded_count', 0)
            ->assertJsonPath('data.indicators.simulated_payments_since', 0)
            ->assertJsonPath('data.billing_enforced', false);
    }

    public function test_audit_log_is_append_only_for_the_runtime_role(): void
    {
        $this->asAdmin($this->viewer)->getJson("/api/v1/admin/accounts/{$this->driver->id}");
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/audit')
            ->assertOk()
            ->assertJsonPath('data.0.action', 'admin.account_viewed')
            ->assertJsonPath('data.0.admin_name', 'Vera');

        foreach (['update core.admin_audit_log set action = action', 'delete from core.admin_audit_log', 'delete from core.users'] as $statement) {
            try {
                DB::transaction(fn () => DB::statement($statement));
                $this->fail("A role de runtime executou: {$statement}");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('permission denied', $exception->getMessage());
            }
        }
    }

    public function test_disabled_admin_loses_the_session(): void
    {
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/me')->assertOk();

        $this->viewer->forceFill(['status' => 'disabled'])->save();
        $this->app['auth']->forgetGuards();

        $this->asAdmin($this->viewer->fresh())->getJson('/api/v1/admin/me')->assertJsonPath('error.code', 'session_invalid');
    }

    public function test_command_creates_admin_with_random_password(): void
    {
        $this->artisan('n1rota:admin:create', ['email' => 'nova@nissitech.test', 'name' => 'Nova', '--role' => 'manager'])
            ->expectsOutputToContain('Senha (exibida uma única vez):')
            ->assertSuccessful();

        $this->assertSame(AdminRole::Manager, AdminUser::query()->where('email', 'nova@nissitech.test')->sole()->role);
        $this->artisan('n1rota:admin:create', ['email' => 'nova@nissitech.test', 'name' => 'Nova'])->assertFailed();
        $this->artisan('n1rota:admin:create', ['email' => 'outra@nissitech.test', 'name' => 'Outra', '--role' => 'root'])->assertFailed();
    }

    private function asAdmin(AdminUser $admin): static
    {
        return $this->fromSpa()->actingAs($admin, 'admin');
    }
}
