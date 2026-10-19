<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Notifications\VerifyEmailNotification;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class EmailVerificationTest extends TestCase
{
    use RefreshTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    public function test_existing_unverified_account_receives_a_signed_link_to_the_spa(): void
    {
        $user = $this->registerViaApi();

        Notification::assertSentTo($user, VerifyEmailNotification::class, function (VerifyEmailNotification $notification) use ($user) {
            $url = $notification->toMail($user)->actionUrl;

            return str_starts_with($url, 'http://localhost:5173/verificar-email?')
                && str_contains($url, 'signature=')
                && str_contains($url, 'expires=');
        });
    }

    public function test_valid_link_confirms_email_and_unlocks_financial_data(): void
    {
        $user = $this->registerViaApi();
        $this->fromSpa()->getJson('/api/v1/tenant-context')->assertJsonPath('error.code', 'email_not_verified');

        $this->fromSpa()->postJson($this->verificationPath($user))
            ->assertOk()
            ->assertJsonPath('data.email_verified', true);

        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->app['auth']->forgetGuards(); // o próximo request relê o usuário, como em produção
        $this->fromSpa()->getJson('/api/v1/tenant-context')->assertOk();

        // Repetir o link é inofensivo.
        $this->fromSpa()->postJson($this->verificationPath($user))->assertOk();
    }

    public function test_link_works_without_session_in_another_browser(): void
    {
        $user = $this->registerViaApi();
        $path = $this->verificationPath($user);
        $this->app['session']->driver()->flush();
        $this->app['auth']->forgetGuards();

        $this->fromSpa()->postJson($path)->assertOk();
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
    }

    public function test_tampered_expired_or_outdated_links_are_rejected_generically(): void
    {
        $user = $this->registerViaApi();
        $path = $this->verificationPath($user);

        $this->assertInvalidLink(str_replace('signature=', 'signature=0', $path));
        $this->assertInvalidLink(preg_replace('#/verify/[^/]+/#', '/verify/'.$this->registerDriver(verified: false)->id.'/', $path));

        // E-mail trocado: o hash do link anterior não confere mais.
        $user->forceFill(['email' => 'novo@example.com'])->save();
        $this->assertInvalidLink($path);

        $fresh = $this->verificationPath($user->fresh());
        $this->travel(61)->minutes();
        $this->assertInvalidLink($fresh);

        $this->assertFalse($user->fresh()->hasVerifiedEmail());
    }

    public function test_resend_is_limited_and_skipped_when_already_verified(): void
    {
        $user = $this->registerViaApi();
        Notification::fake();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->fromSpa()->postJson('/api/v1/auth/email/verification-notification')->assertAccepted();
        }
        $this->fromSpa()->postJson('/api/v1/auth/email/verification-notification')->assertTooManyRequests();
        Notification::assertSentToTimes($user, VerifyEmailNotification::class, 3);

        // Outro navegador, outro motorista já confirmado.
        $this->app['session']->driver()->flush();
        $this->app['auth']->forgetGuards();
        $verified = $this->registerDriver();
        $this->actingAsDriver($verified)
            ->postJson('/api/v1/auth/email/verification-notification')
            ->assertOk()
            ->assertJsonPath('data.email_verified', true);
        Notification::assertNotSentTo($verified, VerifyEmailNotification::class);
    }

    public function test_resend_requires_authentication(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/email/verification-notification')->assertUnauthorized();
    }

    private function registerViaApi(): User
    {
        // Contas legadas continuam usando a confirmação anterior; o cadastro
        // comercial recebe seu link de ativação somente após o pagamento.
        $user = $this->registerDriver(email: 'carla@example.com', verified: false);
        $user->sendEmailVerificationNotification();
        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => $user->email,
            'password' => UserFactory::DEFAULT_PASSWORD])->assertOk();

        return $user;
    }

    /** Caminho da API equivalente ao link enviado por e-mail (o SPA faz esta conversão). */
    private function verificationPath(User $user): string
    {
        $notification = new VerifyEmailNotification;
        parse_str((string) parse_url($notification->toMail($user)->actionUrl, PHP_URL_QUERY), $query);

        return "/api/v1/auth/email/verify/{$query['id']}/{$query['hash']}?".http_build_query([
            'expires' => $query['expires'],
            'signature' => $query['signature'],
        ]);
    }

    private function assertInvalidLink(string $path): void
    {
        $this->fromSpa()->postJson($path)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'invalid_verification_link')
            ->assertJsonPath('error.message', 'Link de confirmação inválido ou expirado. Solicite um novo.');
    }
}
