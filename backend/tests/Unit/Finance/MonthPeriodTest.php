<?php

namespace Tests\Unit\Finance;

use App\Domain\Finance\MonthPeriod;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MonthPeriodTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function months(): array
    {
        return [
            'mês de 31 dias' => ['2026-10', '2026-10-01', '2026-10-31'],
            'fevereiro comum' => ['2026-02', '2026-02-01', '2026-02-28'],
            'fevereiro bissexto' => ['2028-02', '2028-02-01', '2028-02-29'],
            'virada de ano' => ['2026-12', '2026-12-01', '2026-12-31'],
        ];
    }

    #[DataProvider('months')]
    public function test_month_boundaries(string $month, string $start, string $end): void
    {
        $period = MonthPeriod::fromString($month);

        $this->assertSame($month, $period->month());
        $this->assertSame($start, $period->start->toDateString());
        $this->assertSame($end, $period->end->toDateString());
    }

    public function test_period_containing_a_date(): void
    {
        $period = MonthPeriod::containing(CarbonImmutable::parse('2026-10-31 23:59:59'));

        $this->assertSame('2026-10', $period->month());
    }

    public function test_invalid_month_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        MonthPeriod::fromString('2026-13');
    }
}
