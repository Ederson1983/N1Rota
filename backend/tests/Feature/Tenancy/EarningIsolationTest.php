<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Models\User;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Fluxo prioritário do doc. mestre §16.1: o segundo motorista é impedido de
 * acessar os dados do primeiro (BOLA/IDOR). Recursos de outro tenant são
 * respondidos como 404, sem revelar sua existência.
 */
final class EarningIsolationTest extends TestCase
{
    use RefreshTestDatabase;

    private User $alice;

    private User $bob;

    private DriverProfile $aliceProfile;

    private Earning $aliceEarning;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alice = $this->registerDriver();
        $this->bob = $this->registerDriver();
        $this->aliceProfile = $this->profileOf($this->alice);
        $this->aliceEarning = Earning::factory()->forProfile($this->aliceProfile)->create([
            'created_by' => $this->alice->id,
        ]);
    }

    public function test_owner_can_read_own_earning(): void
    {
        $this->actingAsDriver($this->alice)
            ->getJson($this->earningUrl())
            ->assertOk()
            ->assertJsonPath('data.id', $this->aliceEarning->id);
    }

    public function test_other_driver_cannot_read_earning(): void
    {
        $this->actingAsDriver($this->bob)
            ->getJson($this->earningUrl())
            ->assertNotFound()
            ->assertJsonPath('error.code', 'not_found')
            ->assertJsonMissingPath('data');
    }

    public function test_other_driver_cannot_list_earnings_of_foreign_profile(): void
    {
        $this->actingAsDriver($this->bob)
            ->getJson("/api/v1/profiles/{$this->aliceProfile->id}/earnings")
            ->assertNotFound();
    }

    public function test_other_driver_cannot_view_foreign_profile_or_dashboard(): void
    {
        $this->actingAsDriver($this->bob)
            ->getJson("/api/v1/profiles/{$this->aliceProfile->id}")
            ->assertNotFound();

        $this->actingAsDriver($this->bob)
            ->getJson("/api/v1/profiles/{$this->aliceProfile->id}/dashboard")
            ->assertNotFound();
    }

    public function test_other_driver_cannot_update_earning(): void
    {
        $this->actingAsDriver($this->bob)
            ->putJson($this->earningUrl(), $this->validPayload(['amount' => '1.00']))
            ->assertNotFound();

        $this->asTenantOf($this->alice, fn () => $this->assertDatabaseHas('finance.earnings', [
            'id' => $this->aliceEarning->id,
            'amount' => $this->aliceEarning->amount,
        ]));
    }

    public function test_other_driver_cannot_delete_earning(): void
    {
        $this->actingAsDriver($this->bob)
            ->deleteJson($this->earningUrl())
            ->assertNotFound();

        $this->asTenantOf($this->alice, fn () => $this->assertDatabaseHas('finance.earnings', [
            'id' => $this->aliceEarning->id,
            'deleted_at' => null,
        ]));
    }

    public function test_other_driver_cannot_create_earning_in_foreign_profile(): void
    {
        $this->actingAsDriver($this->bob)
            ->postJson("/api/v1/profiles/{$this->aliceProfile->id}/earnings", $this->validPayload())
            ->assertNotFound();

        $this->assertRowsPerTenant('finance.earnings', [[$this->alice, 1], [$this->bob, 0]]);
    }

    public function test_listing_only_returns_own_earnings(): void
    {
        $bobProfile = $this->profileOf($this->bob);
        Earning::factory()->count(2)->forProfile($bobProfile)->create(['created_by' => $this->bob->id]);

        $response = $this->actingAsDriver($this->bob)
            ->getJson("/api/v1/profiles/{$bobProfile->id}/earnings")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertNotContains($this->aliceEarning->id, array_column($response->json('data'), 'id'));
    }

    public function test_tenant_and_profile_ids_from_client_are_rejected(): void
    {
        $bobProfile = $this->profileOf($this->bob);

        $this->actingAsDriver($this->bob)
            ->postJson("/api/v1/profiles/{$bobProfile->id}/earnings", $this->validPayload([
                'tenant_id' => $this->aliceProfile->tenant_id,
                'profile_id' => $this->aliceProfile->id,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('tenant_id', 'error.fields')
            ->assertJsonValidationErrorFor('profile_id', 'error.fields');

        $this->assertRowsPerTenant('finance.earnings', [[$this->alice, 1], [$this->bob, 0]]);
    }

    public function test_earning_is_not_reachable_through_another_profile_of_same_tenant(): void
    {
        $this->actingAsDriver($this->alice)
            ->postJson('/api/v1/profiles', ['profile_type' => ProfileType::Renter->value])
            ->assertCreated();

        $renterProfile = $this->profileOf($this->alice, ProfileType::Renter);

        $this->actingAsDriver($this->alice)
            ->getJson("/api/v1/profiles/{$renterProfile->id}/earnings/{$this->aliceEarning->id}")
            ->assertNotFound();
    }

    public function test_malformed_identifiers_return_not_found(): void
    {
        $this->actingAsDriver($this->alice)
            ->getJson("/api/v1/profiles/{$this->aliceProfile->id}/earnings/not-a-uuid")
            ->assertNotFound();
    }

    public function test_guest_cannot_access_earnings(): void
    {
        $this->fromSpa()
            ->getJson($this->earningUrl())
            ->assertUnauthorized()
            ->assertJsonPath('error.code', 'unauthenticated');
    }

    private function earningUrl(): string
    {
        return "/api/v1/profiles/{$this->aliceProfile->id}/earnings/{$this->aliceEarning->id}";
    }

    /** @return array<string, mixed> */
    private function validPayload(array $overrides = []): array
    {
        return array_merge([
            'work_date' => now('America/Sao_Paulo')->toDateString(),
            'platform' => 'uber',
            'shift' => 'morning',
            'amount' => '150.00',
            'amount_basis' => 'net',
        ], $overrides);
    }
}
