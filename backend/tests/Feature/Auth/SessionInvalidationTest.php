<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Enums\UserStatus;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class SessionInvalidationTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_session_of_suspended_user_is_ended_on_the_next_request(): void
    {
        $driver = $this->registerDriver();
        $this->actingAsDriver($driver)->getJson('/api/v1/me')->assertOk();

        $driver->forceFill(['status' => UserStatus::Suspended])->save();

        $this->fromSpa()->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'session_invalid');

        // A sessão foi destruída: a requisição seguinte já não tem usuário.
        $this->assertGuest('web');
    }

    public function test_unverified_user_keeps_session_but_not_financial_data(): void
    {
        $driver = $this->registerDriver(verified: false);
        $profile = $this->profileOf($driver);

        $this->actingAsDriver($driver)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email_verified', false);
        $this->actingAsDriver($driver)
            ->getJson("/api/v1/profiles/{$profile->id}/earnings")
            ->assertForbidden()
            ->assertJsonPath('error.code', 'email_not_verified');
    }
}
