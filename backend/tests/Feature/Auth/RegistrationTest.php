<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\Models\User;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class RegistrationTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_registration_creates_identity_tenant_membership_and_profile(): void
    {
        $response = $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload());

        $response->assertCreated()
            ->assertJsonPath('data.email', 'carlos@example.com')
            ->assertJsonPath('data.name', 'Carlos Silva')
            ->assertJsonMissingPath('data.password');

        $user = User::query()->where('email', 'carlos@example.com')->sole();
        $tenant = $this->tenantOf($user);

        $this->assertSame('Carlos Silva', $tenant->display_name);
        $this->assertSame('America/Sao_Paulo', $tenant->timezone);
        $this->assertDatabaseHas('core.tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'status' => 'active',
        ]);
        $this->asTenantOf($user, fn () => $this->assertDatabaseHas('finance.driver_profiles', [
            'tenant_id' => $tenant->id,
            'profile_type' => 'renter',
        ]));
    }

    public function test_registered_driver_is_authenticated_with_resolved_tenant(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload())->assertCreated();

        $this->fromSpa()->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'carlos@example.com')
            ->assertJsonPath('data.email_verified', false);

        // Dados financeiros só depois de confirmar o e-mail.
        $this->fromSpa()->getJson('/api/v1/tenant-context')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'email_not_verified');

        User::query()->where('email', 'carlos@example.com')->sole()->markEmailAsVerified();
        $this->app['auth']->forgetGuards(); // o próximo request relê o usuário, como em produção

        $this->fromSpa()->getJson('/api/v1/tenant-context')
            ->assertOk()
            ->assertJsonPath('data.membership.role', 'owner')
            ->assertJsonPath('data.profiles.0.profile_type', 'renter');
    }

    public function test_password_is_stored_hashed(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload())->assertCreated();

        $hash = User::query()->where('email', 'carlos@example.com')->value('password');

        $this->assertNotSame('senhaForte123', $hash);
        $this->assertTrue(password_verify('senhaForte123', $hash));
    }

    public function test_email_is_normalized(): void
    {
        $this->fromSpa()
            ->postJson('/api/v1/auth/register', $this->payload(['email' => '  Carlos@Example.COM ']))
            ->assertCreated()
            ->assertJsonPath('data.email', 'carlos@example.com');
    }

    public function test_duplicate_email_is_rejected_case_insensitively(): void
    {
        $this->registerDriver(email: 'carlos@example.com');

        $this->fromSpa()
            ->postJson('/api/v1/auth/register', $this->payload(['email' => 'CARLOS@example.com']))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('email', 'error.fields');

        $this->assertDatabaseCount('core.users', 1);
        $this->assertDatabaseCount('core.tenants', 1);
    }

    public function test_weak_password_is_rejected(): void
    {
        $this->fromSpa()
            ->postJson('/api/v1/auth/register', $this->payload([
                'password' => 'curta',
                'password_confirmation' => 'curta',
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'validation_failed')
            ->assertJsonValidationErrorFor('password', 'error.fields');
    }

    public function test_password_confirmation_must_match(): void
    {
        $this->fromSpa()
            ->postJson('/api/v1/auth/register', $this->payload(['password_confirmation' => 'outraSenha123']))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('password', 'error.fields');
    }

    public function test_profile_type_must_be_owner_or_renter(): void
    {
        $this->fromSpa()
            ->postJson('/api/v1/auth/register', $this->payload(['profile_type' => 'fleet']))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('profile_type', 'error.fields');

        $this->assertDatabaseCount('core.users', 0);
    }

    public function test_validation_messages_are_in_portuguese(): void
    {
        $this->fromSpa()
            ->postJson('/api/v1/auth/register', [])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'O campo e-mail é obrigatório.');
    }

    public function test_registration_from_unauthorized_origin_is_refused_without_side_effects(): void
    {
        $this->withHeaders(['Origin' => 'https://site-malicioso.example', 'Accept' => 'application/json'])
            ->postJson('/api/v1/auth/register', $this->payload())
            ->assertForbidden()
            ->assertJsonPath('error.code', 'forbidden');

        $this->assertDatabaseCount('core.users', 0);
        $this->assertDatabaseCount('core.tenants', 0);
    }

    public function test_authenticated_driver_cannot_register_again(): void
    {
        $user = $this->registerDriver();

        $this->actingAsDriver($user)
            ->postJson('/api/v1/auth/register', $this->payload())
            ->assertConflict()
            ->assertJsonPath('error.code', 'conflict');
    }

    /** @return array<string, string> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Carlos Silva',
            'email' => 'carlos@example.com',
            'password' => 'senhaForte123',
            'password_confirmation' => 'senhaForte123',
            'profile_type' => 'renter',
        ], $overrides);
    }
}
