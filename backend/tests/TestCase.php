<?php

namespace Tests;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\Scopes\TenantScope;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** Origem do SPA autorizada em SANCTUM_STATEFUL_DOMAINS. */
    protected const SPA_ORIGIN = 'http://localhost:5173';

    /** Requisições como o SPA React (sessão + cookies stateful do Sanctum). */
    protected function fromSpa(): static
    {
        return $this->withHeaders([
            'Origin' => self::SPA_ORIGIN,
            'Referer' => self::SPA_ORIGIN.'/',
            'Accept' => 'application/json',
        ]);
    }

    protected function actingAsDriver(User $user): static
    {
        return $this->fromSpa()->actingAs($user, 'web');
    }

    /** Cadastra um motorista pelo mesmo fluxo de produção. */
    protected function registerDriver(
        ProfileType $profileType = ProfileType::Owner,
        ?string $email = null,
    ): User {
        return app(RegisterDriver::class)->handle(
            name: fake()->name(),
            email: $email ?? fake()->unique()->safeEmail(),
            password: UserFactory::DEFAULT_PASSWORD,
            profileType: $profileType,
        );
    }

    protected function tenantOf(User $user): Tenant
    {
        return TenantMembership::query()->where('user_id', $user->id)->sole()->tenant;
    }

    /** Leitura de verificação, fora do escopo de tenant (apenas em testes). */
    protected function profileOf(User $user, ProfileType $profileType = ProfileType::Owner): DriverProfile
    {
        return DriverProfile::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $this->tenantOf($user)->id)
            ->where('profile_type', $profileType)
            ->sole();
    }
}
