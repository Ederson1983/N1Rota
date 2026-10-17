<?php

namespace Tests\Feature\Privacy;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Privacy\Actions\ProcessAccountDeletion;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Privacy\Notifications\ConfirmAccountDeletionNotification;
use App\Domain\Privacy\PersonalDataDocument;
use App\Domain\Tenancy\Database\RlsAudit;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use ReflectionClassConstant;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** Direitos do titular: exportação e exclusão da conta. */
final class PrivacyTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->driver = $this->registerDriver(email: 'dados@example.com');
        $this->other = $this->registerDriver();

        foreach ([[$this->driver, '123.45'], [$this->other, '999.99']] as [$user, $amount]) {
            Earning::factory()->forProfile($this->profileOf($user))->create(['amount' => $amount, 'created_by' => $user->id]);
        }
    }

    public function test_export_contains_only_the_owners_data_and_is_recorded(): void
    {
        $response = $this->actingAsDriver($this->driver)->get('/api/v1/account/export')->assertOk();

        $this->assertStringContainsString('attachment; filename=n1rota-meus-dados-', (string) $response->headers->get('content-disposition'));
        $export = json_decode($response->streamedContent(), true);

        $this->assertSame('dados@example.com', $export['account']['email']);
        $this->assertArrayNotHasKey('password', $export['account']);
        $this->assertSame(['123.45'], array_column($export['data']['finance.earnings'], 'amount'));
        $this->assertArrayHasKey('billing.subscriptions', $export['data']);
        $this->assertStringNotContainsString('999.99', $response->streamedContent());
        $this->assertDatabaseHas('core.privacy_requests', ['user_id' => $this->driver->id, 'type' => 'export', 'status' => 'completed']);
    }

    public function test_readable_data_copy_is_a_pdf_with_only_the_owners_data(): void
    {
        $response = $this->actingAsDriver($this->driver)->get('/api/v1/account/data-copy.pdf')->assertOk()
            ->assertHeader('content-type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', (string) $response->getContent());
        $this->assertStringContainsString('n1rota-copia-dos-meus-dados-', (string) $response->headers->get('content-disposition'));
        $this->assertDatabaseHas('core.privacy_requests', ['user_id' => $this->driver->id, 'type' => 'access', 'status' => 'completed']);

        // O documento é montado a partir da mesma exportação isolada pelo RLS.
        $export = json_decode($this->actingAsDriver($this->driver)->get('/api/v1/account/export')->streamedContent(), true);
        $document = app(PersonalDataDocument::class)->build($export, now()->toImmutable(), 'America/Sao_Paulo');
        $earnings = collect($document['sections'])->firstWhere('title', 'Ganhos');

        $this->assertSame(['Data', 'Plataforma', 'Turno', 'Valor', 'Base', 'Gorjetas', 'Corridas', 'Km', 'Minutos'], $earnings['headers']);
        $this->assertSame('R$ 123,45', $earnings['rows'][0][3]);
        $this->assertStringNotContainsString('999,99', json_encode($document, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['E-mail', 'dados@example.com'], $document['account'][1]);
    }

    public function test_export_and_deletion_request_remain_available_without_active_subscription(): void
    {
        config(['n1rota.billing.enforce' => true]);

        $this->actingAsDriver($this->driver)->get('/api/v1/account/export')->assertOk();
        $this->actingAsDriver($this->driver)->get('/api/v1/account/data-copy.pdf')->assertOk();
        $this->actingAsDriver($this->driver)
            ->postJson('/api/v1/account/deletion-request', ['password' => UserFactory::DEFAULT_PASSWORD])
            ->assertAccepted();
    }

    public function test_confirmed_deletion_cancels_the_open_subscription_immediately(): void
    {
        config(['n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.billing.simulated_webhook_secret' => 'segredo']);
        $this->activeTestPlan('privacidade-mensal', '10.00');
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'privacidade-mensal', 'accept_terms' => true])->assertCreated();
        $subscription = fn () => $this->asTenantOf($this->driver, fn () => Subscription::withoutGlobalScope(TenantScope::class)->with('plan')->sole());
        app(SimulatedProviderEvents::class)->emit($subscription(), ProviderEventType::PaymentSucceeded);

        $token = $this->requestDeletion();
        $this->actingAsDriver($this->driver)->getJson('/api/v1/account/privacy')
            ->assertOk()
            ->assertJsonPath('data.deletion.status', 'pending_confirmation')
            ->assertJsonPath('data.open_subscription', true);

        $this->app['auth']->forgetGuards();
        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => $token])->assertOk();

        $this->assertSame('canceled', $subscription()->status->value);
        $this->assertSame('account_deletion', $this->asTenantOf($this->driver, fn () => DB::table('billing.subscription_events')->where('to_status', 'canceled')->value('reason')));
    }

    public function test_deletion_requires_password_and_email_confirmation(): void
    {
        $this->actingAsDriver($this->driver)
            ->postJson('/api/v1/account/deletion-request', ['password' => 'errada'])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.password.0', 'Senha incorreta.');

        $token = $this->requestDeletion();
        $this->assertSame(UserStatus::Active, $this->driver->fresh()->status);
        $this->assertNull(DB::table('core.privacy_requests')->where('token_hash', $token)->first(), 'token nunca é gravado em claro');

        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => $token])
            ->assertOk();
        $this->assertSame(UserStatus::DeletionRequested, $this->driver->fresh()->status);

        // Uso único; e a conta não entra mais.
        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => $token])->assertUnprocessable();
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'dados@example.com', 'password' => UserFactory::DEFAULT_PASSWORD])
            ->assertUnprocessable();
    }

    public function test_expired_or_unknown_links_are_rejected(): void
    {
        $token = $this->requestDeletion();
        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => str_repeat('a', 64)])->assertUnprocessable();

        $this->travel(61)->minutes();
        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => $token])->assertUnprocessable();
        $this->assertSame(UserStatus::Active, $this->driver->fresh()->status);
    }

    public function test_without_retention_policy_nothing_is_erased(): void
    {
        $this->confirmDeletion();

        $this->artisan('n1rota:privacy:process-deletions')
            ->expectsOutputToContain('Retenção não definida')
            ->assertSuccessful();

        $this->assertSame(1, $this->asTenantOf($this->driver, fn () => DB::table('finance.earnings')->count()));
        $this->assertSame('dados@example.com', $this->driver->fresh()->email);
    }

    public function test_irreversible_erase_requires_explicit_authorization_and_simulation_erases_nothing(): void
    {
        config(['n1rota.privacy.erase_after_days' => 0, 'n1rota.privacy.auto_erase' => false]);
        $this->confirmDeletion();

        $this->artisan('n1rota:privacy:process-deletions')
            ->expectsOutputToContain('Apagamento automático não autorizado')
            ->assertSuccessful();

        config(['n1rota.privacy.auto_erase' => true]);
        $this->artisan('n1rota:privacy:process-deletions', ['--simular' => true])
            ->expectsOutputToContain('Simulação: 1 exclusão(ões) vencida(s)')
            ->assertSuccessful();

        $this->assertSame(1, $this->asTenantOf($this->driver, fn () => DB::table('finance.earnings')->count()));
        $this->assertSame('dados@example.com', $this->driver->fresh()->email);

        config(['n1rota.privacy.auto_erase' => false]);
        $this->artisan('n1rota:privacy:process-deletions', ['--confirmar' => true])
            ->expectsOutputToContain('1 exclusão(ões) processada(s)')
            ->assertSuccessful();
        $this->assertSame(0, $this->tenantRows($this->driver, 'finance.earnings'));
    }

    public function test_with_retention_policy_data_is_erased_identity_anonymized_and_billing_kept(): void
    {
        config(['n1rota.privacy.erase_after_days' => 0, 'n1rota.privacy.auto_erase' => true]);
        $this->confirmDeletion();

        $this->artisan('n1rota:privacy:process-deletions')->expectsOutputToContain('1 exclusão(ões) processada(s)')->assertSuccessful();

        $user = $this->driver->fresh();
        $this->assertSame(UserStatus::Deleted, $user->status);
        $this->assertSame('Conta excluída', $user->name);
        $this->assertStringEndsWith('@anonimizado.invalid', $user->email);
        $this->assertSame(0, $this->tenantRows($this->driver, 'finance.earnings'));
        $this->assertSame(0, $this->tenantRows($this->driver, 'finance.driver_profiles'));
        $this->assertSame(1, $this->asTenantOf($this->other, fn () => DB::table('finance.earnings')->count()), 'outro tenant intacto');
        $this->assertDatabaseHas('core.privacy_requests', ['user_id' => $this->driver->id, 'type' => 'deletion', 'status' => 'completed']);
    }

    public function test_account_deletion_erases_evaluation_feedback_and_keeps_the_grant_record(): void
    {
        config(['n1rota.privacy.erase_after_days' => 0, 'n1rota.privacy.auto_erase' => true]);
        $admin = AdminUser::create(['name' => 'Olga', 'email' => 'olga@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Owner]);
        DB::scalar('select admin.grant_evaluation(?, 30, ?, 5, ?)', [$this->driver->id, $admin->id, now()]);
        $this->actingAsDriver($this->driver)->postJson('/api/v1/evaluation/feedback', ['overall' => 4, 'ease' => 4, 'features' => 'yes', 'comment' => 'Opinião pessoal'])->assertCreated();
        $this->assertSame(1, $this->tenantRows($this->driver, 'evaluation.feedback'));

        $this->confirmDeletion();
        $this->artisan('n1rota:privacy:process-deletions')->expectsOutputToContain('1 exclusão(ões) processada(s)')->assertSuccessful();

        $this->assertSame(0, $this->tenantRows($this->driver, 'evaluation.feedback'));
        $this->assertSame(1, $this->tenantRows($this->driver, 'evaluation.grants'), 'registro da concessão preservado');
        $this->assertStringEndsWith('@anonimizado.invalid', $this->driver->fresh()->email);
    }

    public function test_erasure_covers_every_finance_and_vehicle_tenant_table(): void
    {
        $listed = (new ReflectionClassConstant(ProcessAccountDeletion::class, 'TENANT_TABLES'))->getValue();
        $tenantTables = array_values(array_filter(
            array_column(app(RlsAudit::class)->run()['tables'], 'table'),
            fn (string $table) => ! str_starts_with($table, 'billing.') && ! str_starts_with($table, 'evaluation.'),
        ));

        sort($listed);
        sort($tenantTables);
        $this->assertSame($tenantTables, $listed);
    }

    private function requestDeletion(): string
    {
        $this->actingAsDriver($this->driver)
            ->postJson('/api/v1/account/deletion-request', ['password' => UserFactory::DEFAULT_PASSWORD])
            ->assertAccepted();

        $token = null;
        Notification::assertSentTo($this->driver, ConfirmAccountDeletionNotification::class, function ($notification, $channels, $notifiable) use (&$token) {
            parse_str((string) parse_url($notification->toMail($notifiable)->actionUrl, PHP_URL_QUERY), $query);
            $token = $query['token'];

            return true;
        });

        return $token;
    }

    private function confirmDeletion(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => $this->requestDeletion()])->assertOk();
        $this->assertSame(PrivacyRequest::CONFIRMED, PrivacyRequest::query()->where('type', 'deletion')->sole()->status);
    }

    private function tenantRows(User $user, string $table): int
    {
        return (int) DB::table('core.tenant_memberships')->where('user_id', $user->id)->get()
            ->sum(fn ($membership) => app(TenantTransaction::class)
                ->run($membership->tenant_id, fn () => DB::table($table)->count()));
    }
}
