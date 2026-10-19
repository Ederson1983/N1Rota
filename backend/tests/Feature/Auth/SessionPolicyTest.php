<?php

namespace Tests\Feature\Auth;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Notifications\ResetPasswordNotification;
use App\Domain\Identity\Notifications\VerifyEmailNotification;
use App\Domain\Privacy\Notifications\ConfirmAccountDeletionNotification;
use App\Domain\Sales\Notifications\ActivateAccountNotification;
use App\Domain\Sales\Notifications\ResumeCheckoutNotification;
use App\Domain\Sales\Notifications\SubscriptionConfirmedNotification;
use App\Http\Middleware\EnforceIdleTimeout;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Política de sessão aprovada: 30 minutos sem atividade real encerram a
 * autenticação em todos os casos (sem "manter conectado"); requisições
 * automáticas não renovam o prazo; logout invalida a sessão. E-mails
 * transacionais saem pela fila.
 */
final class SessionPolicyTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = $this->registerDriver(email: 'lia@example.com');
    }

    public function test_defaults_are_thirty_minutes(): void
    {
        $this->assertSame(30, config('n1rota.auth.idle_minutes'));
        $this->assertSame(1800, EnforceIdleTimeout::limitSeconds());
        $this->assertMatchesRegularExpression('/^SESSION_LIFETIME=30$/m', (string) file_get_contents(base_path('.env.production.example')));
        $this->assertTrue(config('session.http_only'));
    }

    public function test_activity_within_thirty_minutes_keeps_the_session(): void
    {
        $this->login()->assertOk();

        $this->travel(29)->minutes();
        $this->me()->assertOk();
        $this->travel(29)->minutes();
        $this->me()->assertOk();
    }

    public function test_thirty_minutes_without_activity_end_the_session(): void
    {
        $this->login()->assertOk();

        $this->travel(30)->minutes();
        $this->me()->assertUnauthorized()->assertJsonPath('error.code', 'session_expired');

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->me()->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_automatic_requests_do_not_renew_the_period(): void
    {
        $this->login()->assertOk();

        $this->travel(20)->minutes();
        $this->me(passive: true)->assertOk();
        $this->travel(10)->minutes();

        $this->me()->assertUnauthorized()->assertJsonPath('error.code', 'session_expired');
    }

    public function test_remember_option_no_longer_exists(): void
    {
        $response = $this->fromSpa()->postJson('/api/v1/auth/login', [
            'email' => 'lia@example.com',
            'password' => UserFactory::DEFAULT_PASSWORD,
            'remember' => true,
        ])->assertOk();

        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringStartsNotWith('remember_web_', $cookie->getName());
        }
        $this->assertNull($this->driver->fresh()->remember_token);

        $this->travel(31)->minutes();
        $this->me()->assertUnauthorized();
    }

    public function test_logout_invalidates_the_session(): void
    {
        $this->login()->assertOk();

        $this->fromSpa()->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertGuest('web');
        $this->app['auth']->forgetGuards();
        $this->me()->assertUnauthorized();
    }

    public function test_admin_panel_follows_the_same_policy(): void
    {
        AdminUser::create(['name' => 'Olga', 'email' => 'olga@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Owner]);
        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => 'olga@nissitech.test', 'password' => 'senhaDoPainel2026!'])->assertOk();

        $this->travel(29)->minutes();
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk();
        $this->travel(30)->minutes();
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertUnauthorized()->assertJsonPath('error.code', 'session_expired');
    }

    public function test_transactional_emails_are_queued_and_encrypted(): void
    {
        foreach ([
            VerifyEmailNotification::class,
            ResetPasswordNotification::class,
            ActivateAccountNotification::class,
            SubscriptionConfirmedNotification::class,
            ConfirmAccountDeletionNotification::class,
            SubscriptionUpdateNotification::class,
        ] as $notification) {
            $this->assertTrue(is_subclass_of($notification, ShouldQueue::class), $notification.' fora da fila');
            $this->assertTrue(is_subclass_of($notification, ShouldBeEncrypted::class), $notification.' sem criptografia');
        }
    }

    public function test_registration_queues_the_confirmation_without_depending_on_smtp(): void
    {
        $this->offerCommercialRegistration();
        Queue::fake();

        $this->fromSpa()->postJson('/api/v1/auth/register', $this->registration('rui@example.com', 'senhaBoa123'))->assertCreated();

        Queue::assertPushed(SendQueuedNotifications::class, function (SendQueuedNotifications $job): bool {
            return $job->notification instanceof ResumeCheckoutNotification && $job->tries === 5;
        });
    }

    public function test_eight_character_password_is_accepted_and_long_passwords_are_allowed(): void
    {
        $this->offerCommercialRegistration();
        foreach (['abcdef12' => 'oito@example.com', str_repeat('a1', 40) => 'longa@example.com'] as $password => $email) {
            $this->app['auth']->forgetGuards();
            $this->app['session']->driver()->flush();
            $this->fromSpa()->postJson('/api/v1/auth/register', $this->registration($email, $password))->assertCreated();
        }
    }

    private function login(): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/auth/login', [
            'email' => 'lia@example.com',
            'password' => UserFactory::DEFAULT_PASSWORD,
        ]);
    }

    private function me(bool $passive = false): TestResponse
    {
        $request = $this->fromSpa();

        return ($passive ? $request->withHeader(EnforceIdleTimeout::PASSIVE_HEADER, '1') : $request)->getJson('/api/v1/me');
    }

    /** @return array<string, string> */
    private function registration(string $email, string $password): array
    {
        return [
            'name' => 'Teste Senha',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
            'profile_type' => 'owner',
        ];
    }
}
