<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Notifications\ResetPasswordNotification;
use App\Http\Controllers\Api\V1\Auth\PasswordResetController;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class PasswordResetTest extends TestCase
{
    use RefreshTestDatabase;

    private const NEW_PASSWORD = 'novaSenha2026';

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        $this->driver = $this->registerDriver(email: 'dora@example.com');
    }

    public function test_request_response_is_identical_for_existing_unknown_and_suspended_accounts(): void
    {
        $suspended = $this->registerDriver(email: 'suspensa@example.com');
        $suspended->forceFill(['status' => UserStatus::Suspended])->save();

        $bodies = [];
        foreach (['dora@example.com', 'ninguem@example.com', 'suspensa@example.com'] as $email) {
            $response = $this->forgot($email)->assertAccepted();
            $bodies[] = $response->json();
        }

        $this->assertSame(PasswordResetController::GENERIC_MESSAGE, $bodies[0]['data']['message']);
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertSame($bodies[0], $bodies[2]);

        Notification::assertSentTo($this->driver, ResetPasswordNotification::class);
        Notification::assertNotSentTo($suspended, ResetPasswordNotification::class);
        Notification::assertCount(1);
    }

    public function test_valid_token_resets_password_once_and_old_password_stops_working(): void
    {
        $token = $this->requestToken();

        $this->reset($token)->assertOk();

        $this->login(UserFactory::DEFAULT_PASSWORD)->assertUnprocessable();
        $this->login(self::NEW_PASSWORD)->assertOk();

        // Token de uso único.
        $this->fromSpa()->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertInvalidToken($this->reset($token));
    }

    public function test_token_is_stored_hashed_and_expires(): void
    {
        $token = $this->requestToken();

        $stored = DB::table('password_reset_tokens')->where('email', 'dora@example.com')->value('token');
        $this->assertNotSame($token, $stored);

        $this->travel(61)->minutes();
        $this->assertInvalidToken($this->reset($token));
    }

    public function test_wrong_token_and_unknown_email_fail_with_the_same_message(): void
    {
        $this->requestToken();

        $this->assertInvalidToken($this->reset(Str::random(64)));
        $this->assertInvalidToken($this->reset(Str::random(64), 'ninguem@example.com'));
    }

    public function test_reset_ends_every_open_session_of_the_user(): void
    {
        config(['session.driver' => 'database']);
        foreach (['sessao-celular', 'sessao-notebook'] as $id) {
            DB::table('sessions')->insert([
                'id' => $id, 'user_id' => $this->driver->id, 'payload' => '', 'last_activity' => time(),
            ]);
        }

        $this->reset($this->requestToken())->assertOk();

        $this->assertSame(0, DB::table('sessions')->where('user_id', $this->driver->id)->count());
    }

    public function test_reset_confirms_email_ownership(): void
    {
        $unverified = $this->registerDriver(email: 'nova@example.com', verified: false);

        $this->reset($this->requestToken('nova@example.com'), 'nova@example.com')->assertOk();

        $this->assertTrue($unverified->fresh()->hasVerifiedEmail());
    }

    public function test_requests_are_rate_limited_per_email(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->forgot('dora@example.com')->assertAccepted();
        }

        $this->forgot('dora@example.com')->assertTooManyRequests();
    }

    public function test_new_password_must_follow_the_policy(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/reset-password', [
            'token' => $this->requestToken(),
            'email' => 'dora@example.com',
            'password' => 'curta',
            'password_confirmation' => 'curta',
        ])->assertUnprocessable()->assertJsonValidationErrorFor('password', 'error.fields');
    }

    private function forgot(string $email): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => $email]);
    }

    private function requestToken(string $email = 'dora@example.com'): string
    {
        $this->forgot($email)->assertAccepted();

        $token = null;
        Notification::assertSentTo(
            User::query()->where('email', $email)->sole(),
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification, array $channels, User $notifiable) use (&$token) {
                parse_str((string) parse_url($notification->toMail($notifiable)->actionUrl, PHP_URL_QUERY), $query);
                $token = $query['token'];

                return true;
            },
        );

        return $token;
    }

    private function reset(string $token, string $email = 'dora@example.com'): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/auth/reset-password', [
            'token' => $token,
            'email' => $email,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);
    }

    private function login(string $password): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => 'dora@example.com', 'password' => $password]);
    }

    private function assertInvalidToken(TestResponse $response): void
    {
        $response->assertUnprocessable()
            ->assertJsonPath('error.fields.token.0', 'Link de redefinição inválido ou expirado. Solicite um novo.');
    }
}
