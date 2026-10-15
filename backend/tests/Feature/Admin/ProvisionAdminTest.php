<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** Provisionamento e recuperação do acesso ao painel pela linha de comando. */
final class ProvisionAdminTest extends TestCase
{
    use RefreshTestDatabase;

    private const EMAIL = 'nissilab.tech@gmail.com';

    // Senha usada só dentro do teste (nunca em ambiente real).
    private const PASSWORD = 'Teste-Painel-2026!';

    private const PROMPT = 'Senha do painel (mínimo 12 caracteres, com letras maiúsculas, minúsculas, números e símbolo)';

    public function test_creates_owner_with_hidden_password_and_audit(): void
    {
        $this->artisan('n1rota:admin:provision', ['--email' => 'NissiLab.Tech@gmail.com'])
            ->expectsQuestion(self::PROMPT, self::PASSWORD)
            ->expectsQuestion('Repita a senha', self::PASSWORD)
            ->doesntExpectOutputToContain(self::PASSWORD)
            ->assertSuccessful();

        $admin = AdminUser::query()->where('email', self::EMAIL)->sole();
        $this->assertSame(AdminRole::Owner, $admin->role);
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
        $this->assertSame('admin.provisioned', DB::table('core.admin_audit_log')->value('action'));
        $this->assertStringNotContainsString(self::PASSWORD, (string) DB::table('core.admin_audit_log')->value('details'));

        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])
            ->assertOk()
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.role_label', 'Proprietário');
    }

    public function test_rerun_recovers_access_without_duplicating(): void
    {
        AdminUser::create(['name' => 'Equipe', 'email' => self::EMAIL, 'password' => 'Antiga-Senha-2025!', 'role' => AdminRole::Viewer])
            ->forceFill(['status' => 'disabled'])->save();

        $this->artisan('n1rota:admin:provision', ['--email' => self::EMAIL])
            ->expectsQuestion(self::PROMPT, self::PASSWORD)
            ->expectsQuestion('Repita a senha', self::PASSWORD)
            ->assertSuccessful();

        $admin = AdminUser::query()->where('email', self::EMAIL)->sole();
        $this->assertSame('active', $admin->status);
        $this->assertSame(AdminRole::Owner, $admin->role);
        $this->assertTrue(Hash::check(self::PASSWORD, $admin->password));
        $this->assertSame('admin.access_recovered', DB::table('core.admin_audit_log')->value('action'));
    }

    public function test_rejects_weak_or_mismatched_password_without_changes(): void
    {
        $this->artisan('n1rota:admin:provision', ['--email' => self::EMAIL])
            ->expectsQuestion(self::PROMPT, 'curta')
            ->expectsQuestion('Repita a senha', 'curta')
            ->expectsQuestion(self::PROMPT, self::PASSWORD)
            ->expectsQuestion('Repita a senha', 'Outra-Senha-2026!')
            ->expectsQuestion(self::PROMPT, 'semsimbolosoumaiusculas1')
            ->expectsQuestion('Repita a senha', 'semsimbolosoumaiusculas1')
            ->expectsOutputToContain('Nenhuma senha válida informada')
            ->assertFailed();

        $this->assertSame(0, AdminUser::query()->count());
    }

    public function test_refuses_non_interactive_execution(): void
    {
        $this->artisan('n1rota:admin:provision', ['--email' => self::EMAIL, '--no-interaction' => true])
            ->assertFailed();

        $this->assertSame(0, AdminUser::query()->count());
    }

    public function test_driver_with_same_email_gets_no_panel_access(): void
    {
        $driver = $this->registerDriver(email: self::EMAIL);

        // Credenciais do motorista não abrem o painel.
        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => self::EMAIL, 'password' => UserFactory::DEFAULT_PASSWORD])
            ->assertUnprocessable();
        $this->actingAsDriver($driver)->getJson('/api/v1/admin/me')->assertUnauthorized();
        $this->assertSame(0, AdminUser::query()->count());
    }

    public function test_production_owner_requires_explicit_confirmation(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        // O comando antigo, de senha aleatória, não cria proprietários em produção.
        $this->artisan('n1rota:admin:create', ['email' => self::EMAIL, 'name' => 'Equipe', '--role' => 'owner'])
            ->expectsOutputToContain('n1rota:admin:provision --production')
            ->assertFailed();

        $this->artisan('n1rota:admin:provision', ['--email' => self::EMAIL])
            ->expectsOutputToContain('exige --production')
            ->assertFailed();

        $this->artisan('n1rota:admin:provision', ['--email' => self::EMAIL, '--production' => true])
            ->expectsQuestion('Ambiente de PRODUÇÃO. Digite o e-mail '.self::EMAIL.' para confirmar', 'outro@exemplo.com')
            ->assertFailed();

        $this->assertSame(0, AdminUser::query()->count());
    }
}
