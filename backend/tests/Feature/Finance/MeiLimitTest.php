<?php

namespace Tests\Feature\Finance;

use App\Domain\Finance\Mei\MeiLimitStatus;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Limite anual do MEI por ano e faixas de alerta com valores em reais exatos.
 * Limite de teste R$ 10.000,00: cada faturamento abaixo cai exatamente na faixa.
 */
final class MeiLimitTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    private DriverProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 15:00:00', 'UTC'));
        $this->driver = $this->registerDriver();
        $this->profile = $this->profileOf($this->driver);
    }

    /** @return array<string, array{string, string, string|null, string, string|null}> */
    public static function thresholds(): array
    {
        return [
            '74,99%' => ['7499.00', MeiLimitStatus::NORMAL, '74.99', '2501.00', null],
            '75%' => ['7500.00', MeiLimitStatus::ATTENTION, '75.00', '2500.00', null],
            '89,99%' => ['8999.00', MeiLimitStatus::ATTENTION, '89.99', '1001.00', null],
            '90%' => ['9000.00', MeiLimitStatus::CRITICAL, '90.00', '1000.00', null],
            '99,99%' => ['9999.00', MeiLimitStatus::CRITICAL, '99.99', '1.00', null],
            'um centavo antes de 100%' => ['9999.99', MeiLimitStatus::CRITICAL, '99.99', '0.01', null],
            '100%' => ['10000.00', MeiLimitStatus::REACHED, '100.00', '0.00', null],
            'um centavo acima' => ['10000.01', MeiLimitStatus::EXCEEDED, '100.00', '0.00', '0.01'],
            'bem acima' => ['12500.00', MeiLimitStatus::EXCEEDED, '125.00', '0.00', '2500.00'],
        ];
    }

    #[DataProvider('thresholds')]
    public function test_status_follows_exact_money_thresholds(string $revenue, string $status, ?string $percent, string $remaining, ?string $excess): void
    {
        $this->saveLimit('10000');
        $this->api()->putJson('/api/v1/mei/2026-03', ['gross_revenue' => $revenue])->assertOk();

        $this->api()->getJson('/api/v1/mei?year=2026')->assertOk()
            ->assertJsonPath('data.annual_limit', '10000.00')
            ->assertJsonPath('data.summary.limit_status', $status)
            ->assertJsonPath('data.summary.limit_used_percent', $percent)
            ->assertJsonPath('data.summary.limit_remaining', $remaining)
            ->assertJsonPath('data.summary.limit_excess', $excess);
    }

    public function test_without_limit_nothing_is_presumed(): void
    {
        $this->api()->putJson('/api/v1/mei/2026-03', ['gross_revenue' => '50000'])->assertOk();

        $this->api()->getJson('/api/v1/mei?year=2026')
            ->assertJsonPath('data.annual_limit', null)
            ->assertJsonPath('data.summary.limit_status', MeiLimitStatus::NOT_CONFIGURED)
            ->assertJsonPath('data.summary.limit_used_percent', null)
            ->assertJsonPath('data.summary.limit_remaining', null)
            ->assertJsonPath('data.summary.limit_excess', null);
    }

    public function test_limit_belongs_to_its_year_only(): void
    {
        $this->saveLimit('10000', 2026);
        $this->saveLimit('8000', 2025);
        $this->api()->putJson('/api/v1/mei/2025-06', ['gross_revenue' => '7000'])->assertOk();
        $this->api()->putJson('/api/v1/mei/2026-06', ['gross_revenue' => '7000'])->assertOk();

        $this->api()->getJson('/api/v1/mei?year=2025')
            ->assertJsonPath('data.annual_limit', '8000.00')
            ->assertJsonPath('data.summary.limit_status', MeiLimitStatus::ATTENTION);
        $this->api()->getJson('/api/v1/mei?year=2026')
            ->assertJsonPath('data.annual_limit', '10000.00')
            ->assertJsonPath('data.summary.limit_status', MeiLimitStatus::NORMAL);
        $this->api()->getJson('/api/v1/mei?year=2024')
            ->assertJsonPath('data.annual_limit', null)
            ->assertJsonPath('data.summary.limit_status', MeiLimitStatus::NOT_CONFIGURED);

        // Sem ano: vale o ano corrente da conta. Nulo remove só aquele ano.
        $this->api()->putJson('/api/v1/mei/limit', ['annual_limit' => null])->assertOk()->assertJsonPath('data.year', 2026);
        $this->api()->getJson('/api/v1/mei?year=2026')->assertJsonPath('data.annual_limit', null);
        $this->api()->getJson('/api/v1/mei?year=2025')->assertJsonPath('data.annual_limit', '8000.00');
    }

    public function test_legacy_single_limit_is_read_for_the_year_it_was_entered(): void
    {
        // Como a migração faz: o valor único antigo vira o limite do ano em que foi informado.
        $tenantId = $this->tenantOf($this->driver)->id;
        $this->asTenantOf($this->driver, fn () => DB::insert(
            "insert into finance.mei_annual_limits (id, tenant_id, year, annual_limit, source, created_at, updated_at)
             values (gen_random_uuid(), ?, 2026, 81000, 'legacy', now(), now())",
            [$tenantId],
        ));

        $this->api()->getJson('/api/v1/mei?year=2026')
            ->assertJsonPath('data.annual_limit', '81000.00')
            ->assertJsonPath('data.annual_limit_source', 'legacy');

        // Ao confirmar o valor, passa a ser "informado pelo motorista".
        $this->saveLimit('81000', 2026);
        $this->api()->getJson('/api/v1/mei?year=2026')->assertJsonPath('data.annual_limit_source', 'user');
    }

    public function test_limits_are_isolated_between_accounts(): void
    {
        $this->saveLimit('10000');
        $other = $this->registerDriver();

        $this->actingAsDriver($other)->getJson('/api/v1/mei?year=2026')
            ->assertJsonPath('data.annual_limit', null);
        $this->assertRowsPerTenant('finance.mei_annual_limits', [[$this->driver, 1], [$other, 0]]);
    }

    public function test_invalid_limits_are_rejected(): void
    {
        $this->api()->putJson('/api/v1/mei/limit', ['annual_limit' => '0'])->assertUnprocessable();
        $this->api()->putJson('/api/v1/mei/limit', ['annual_limit' => '-1'])->assertUnprocessable();
        $this->api()->putJson('/api/v1/mei/limit', ['annual_limit' => '100', 'year' => 1999])->assertUnprocessable();
        $this->api()->putJson('/api/v1/mei/limit', [])->assertUnprocessable();
    }

    public function test_dashboard_shows_summary_alert_from_75_percent_of_current_year(): void
    {
        $this->saveLimit('10000');
        $this->api()->putJson('/api/v1/mei/2026-02', ['gross_revenue' => '7000'])->assertOk();
        $this->dashboard()->assertJsonPath('data.mei_alert', null);

        $this->api()->putJson('/api/v1/mei/2026-03', ['gross_revenue' => '3500'])->assertOk();
        $this->dashboard()
            ->assertJsonPath('data.mei_alert.year', 2026)
            ->assertJsonPath('data.mei_alert.status', MeiLimitStatus::EXCEEDED)
            ->assertJsonPath('data.mei_alert.excess', '500.00');

        // Limite de outro ano não gera aviso no ano corrente.
        $this->api()->putJson('/api/v1/mei/limit', ['annual_limit' => null])->assertOk();
        $this->saveLimit('1000', 2025);
        $this->dashboard()->assertJsonPath('data.mei_alert', null);
    }

    private function saveLimit(string $value, ?int $year = null): void
    {
        $this->api()->putJson('/api/v1/mei/limit', array_filter(['annual_limit' => $value, 'year' => $year]))->assertOk();
    }

    private function dashboard(): TestResponse
    {
        return $this->api()->getJson("/api/v1/profiles/{$this->profile->id}/dashboard?month=2026-10")->assertOk();
    }

    private function api(): static
    {
        return $this->actingAsDriver($this->driver);
    }
}
