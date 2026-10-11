<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Enums\MembershipStatus;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Http\Middleware\ResolveTenantContext;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class TenantResolutionTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_context_exposes_only_the_authorized_tenant(): void
    {
        $driver = $this->registerDriver();
        $tenant = $this->tenantOf($driver);

        $this->actingAsDriver($driver)
            ->getJson('/api/v1/tenant-context')
            ->assertOk()
            ->assertJsonPath('data.tenant.id', $tenant->id)
            ->assertJsonPath('data.tenant.timezone', 'America/Sao_Paulo')
            ->assertJsonPath('data.tenant.today', now('America/Sao_Paulo')->toDateString())
            ->assertJsonCount(1, 'data.profiles');
    }

    public function test_user_without_membership_is_denied(): void
    {
        $orphan = User::factory()->create();

        $this->actingAsDriver($orphan)
            ->getJson('/api/v1/tenant-context')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tenant_context_unavailable');
    }

    public function test_revoked_membership_is_denied(): void
    {
        $driver = $this->registerDriver();
        TenantMembership::query()->where('user_id', $driver->id)->update(['status' => MembershipStatus::Revoked]);

        $this->actingAsDriver($driver)
            ->getJson('/api/v1/tenant-context')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'tenant_context_unavailable');
    }

    public function test_suspended_tenant_is_denied(): void
    {
        $driver = $this->registerDriver();
        $this->tenantOf($driver)->forceFill(['status' => TenantStatus::Suspended])->save();

        $this->actingAsDriver($driver)
            ->getJson('/api/v1/tenant-context')
            ->assertForbidden();
    }

    public function test_session_pointing_to_foreign_tenant_is_ignored(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->actingAsDriver($bob)
            ->withSession([ResolveTenantContext::SESSION_KEY => $this->tenantOf($alice)->id])
            ->getJson('/api/v1/tenant-context')
            ->assertOk()
            ->assertJsonPath('data.tenant.id', $this->tenantOf($bob)->id);
    }

    public function test_tenant_header_from_client_has_no_effect(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->actingAsDriver($bob)
            ->withHeader('X-Tenant-Id', $this->tenantOf($alice)->id)
            ->getJson('/api/v1/tenant-context?tenant_id='.$this->tenantOf($alice)->id)
            ->assertOk()
            ->assertJsonPath('data.tenant.id', $this->tenantOf($bob)->id);
    }
}
