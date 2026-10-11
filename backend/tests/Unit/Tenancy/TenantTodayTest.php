<?php

namespace Tests\Unit\Tenancy;

use App\Domain\Tenancy\Models\Tenant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Regressão do Rota Livre: hoje() usava new Date().toISOString() (UTC),
 * registrando ganhos noturnos no dia seguinte para motoristas no Brasil.
 */
final class TenantTodayTest extends TestCase
{
    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_today_uses_tenant_timezone_not_utc(): void
    {
        // 23:30 em São Paulo = 02:30 UTC do dia seguinte.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-12 02:30:00', 'UTC'));

        $tenant = new Tenant(['timezone' => 'America/Sao_Paulo']);

        $this->assertSame('2026-10-11', $tenant->today()->toDateString());
    }
}
