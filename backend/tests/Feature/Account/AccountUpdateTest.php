<?php

namespace Tests\Feature\Account;

use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class AccountUpdateTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->driver = $this->registerDriver();
    }

    public function test_driver_updates_name_city_platforms_and_timezone(): void
    {
        $this->update([
            'name' => '  Carlos Silva ',
            'city' => 'Manaus',
            'platforms' => ['uber', 'ninety_nine'],
            'timezone' => 'America/Manaus',
        ])
            ->assertOk()
            ->assertJsonPath('data.tenant.display_name', 'Carlos Silva')
            ->assertJsonPath('data.tenant.city', 'Manaus')
            ->assertJsonPath('data.tenant.platforms', ['uber', 'ninety_nine'])
            ->assertJsonPath('data.tenant.timezone', 'America/Manaus');

        $this->assertSame('Carlos Silva', $this->driver->fresh()->name);
    }

    public function test_operational_timezone_defines_today(): void
    {
        // 03:30 UTC de 16/10 = 23:30 de 15/10 em Manaus (UTC−4) e 00:30 de 16/10 em São Paulo.
        $this->travelTo(CarbonImmutable::parse('2026-10-16 03:30:00', 'UTC'));

        $this->actingAsDriver($this->driver)->getJson('/api/v1/tenant-context')
            ->assertJsonPath('data.tenant.today', '2026-10-16');

        $this->update(['timezone' => 'America/Manaus'])
            ->assertJsonPath('data.tenant.today', '2026-10-15');
    }

    public function test_invalid_values_are_rejected(): void
    {
        $this->update(['timezone' => 'Europe/Lisbon'])->assertUnprocessable()
            ->assertJsonValidationErrorFor('timezone', 'error.fields');
        $this->update(['platforms' => ['taxi']])->assertUnprocessable();
        $this->update(['platforms' => ['uber', 'uber']])->assertUnprocessable();
        $this->update(['name' => 'A'])->assertUnprocessable();
    }

    public function test_guest_cannot_update_account(): void
    {
        $this->fromSpa()->putJson('/api/v1/account', $this->payload())->assertUnauthorized();
    }

    private function update(array $overrides): TestResponse
    {
        return $this->actingAsDriver($this->driver)->putJson('/api/v1/account', $this->payload($overrides));
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ana Souza',
            'city' => 'São Paulo',
            'platforms' => ['uber'],
            'timezone' => 'America/Sao_Paulo',
        ], $overrides);
    }
}
