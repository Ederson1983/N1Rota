<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class SessionTest extends TestCase
{
    use RefreshTestDatabase;

    private const GENERIC_LOGIN_ERROR = 'E-mail ou senha incorretos.';

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = $this->registerDriver(email: 'ana@example.com');
    }

    public function test_driver_can_log_in_and_access_protected_route(): void
    {
        $this->login('ana@example.com', UserFactory::DEFAULT_PASSWORD)
            ->assertOk()
            ->assertJsonPath('data.id', $this->driver->id);

        $this->assertAuthenticatedAs($this->driver, 'web');
        $this->fromSpa()->getJson('/api/v1/me')->assertOk();
    }

    public function test_login_email_is_case_insensitive(): void
    {
        $this->login('  ANA@example.com', UserFactory::DEFAULT_PASSWORD)->assertOk();
    }

    public function test_wrong_password_returns_generic_error(): void
    {
        $this->login('ana@example.com', 'senhaErrada99')
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', self::GENERIC_LOGIN_ERROR);

        $this->assertGuest('web');
    }

    public function test_unknown_email_returns_same_generic_error(): void
    {
        $this->login('ninguem@example.com', UserFactory::DEFAULT_PASSWORD)
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', self::GENERIC_LOGIN_ERROR);
    }

    public function test_suspended_user_cannot_log_in(): void
    {
        $this->driver->forceFill(['status' => UserStatus::Suspended])->save();

        $this->login('ana@example.com', UserFactory::DEFAULT_PASSWORD)
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', self::GENERIC_LOGIN_ERROR);

        $this->assertGuest('web');
    }

    public function test_login_attempts_are_rate_limited(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->login('ana@example.com', 'senhaErrada99')->assertUnprocessable();
        }

        $this->login('ana@example.com', UserFactory::DEFAULT_PASSWORD)
            ->assertTooManyRequests()
            ->assertJsonPath('error.code', 'too_many_requests')
            ->assertHeader('Retry-After');
    }

    public function test_logout_ends_the_session(): void
    {
        $this->login('ana@example.com', UserFactory::DEFAULT_PASSWORD)->assertOk();

        $this->fromSpa()->postJson('/api/v1/auth/logout')->assertNoContent();

        $this->assertGuest('web');
    }

    public function test_login_from_unauthorized_origin_is_refused(): void
    {
        $this->withHeaders(['Accept' => 'application/json'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'ana@example.com',
                'password' => UserFactory::DEFAULT_PASSWORD,
            ])
            ->assertForbidden();

        $this->assertGuest('web');
    }

    public function test_unauthenticated_request_returns_stable_error_envelope(): void
    {
        $response = $this->fromSpa()->getJson('/api/v1/me');

        $response->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated')
            ->assertJsonStructure(['error' => ['code', 'message', 'correlation_id']]);

        $this->assertSame(
            $response->json('error.correlation_id'),
            $response->headers->get('X-Correlation-Id'),
        );
    }

    private function login(string $email, string $password): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/auth/login', [
            'email' => $email,
            'password' => $password,
        ]);
    }
}
