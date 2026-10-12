<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Enums\ProfileType;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class DriverProfileTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_driver_lists_own_profiles(): void
    {
        $driver = $this->registerDriver(ProfileType::Renter);
        $this->registerDriver();

        $this->actingAsDriver($driver)
            ->getJson('/api/v1/profiles')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.profile_type', 'renter');
    }

    public function test_driver_adds_the_other_vehicle_profile(): void
    {
        $driver = $this->registerDriver(ProfileType::Owner);

        $this->actingAsDriver($driver)
            ->postJson('/api/v1/profiles', ['profile_type' => 'renter'])
            ->assertCreated()
            ->assertJsonPath('data.profile_type', 'renter')
            ->assertJsonPath('data.status', 'active');

        $this->asTenantOf($driver, fn () => $this->assertDatabaseHas('finance.driver_profiles', [
            'tenant_id' => $this->tenantOf($driver)->id,
            'profile_type' => 'renter',
        ]));
    }

    public function test_duplicate_profile_type_returns_conflict(): void
    {
        $driver = $this->registerDriver(ProfileType::Owner);

        $this->actingAsDriver($driver)
            ->postJson('/api/v1/profiles', ['profile_type' => 'owner'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'conflict');
    }

    public function test_tenant_id_cannot_be_chosen_by_client(): void
    {
        $alice = $this->registerDriver();
        $bob = $this->registerDriver();

        $this->actingAsDriver($bob)
            ->postJson('/api/v1/profiles', [
                'profile_type' => 'renter',
                'tenant_id' => $this->tenantOf($alice)->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('tenant_id', 'error.fields');

        $this->asTenantOf($alice, fn () => $this->assertDatabaseMissing('finance.driver_profiles', [
            'tenant_id' => $this->tenantOf($alice)->id,
            'profile_type' => 'renter',
        ]));
    }
}
