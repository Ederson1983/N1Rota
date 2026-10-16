<?php

namespace Tests\Unit\Billing;

use App\Domain\Billing\BillingCycle;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Datas de renovação mensal: meses curtos, fevereiro, ano bissexto e virada de ano. */
final class BillingCycleTest extends TestCase
{
    /** @return iterable<string, array{string, int, string}> */
    public static function monthly(): iterable
    {
        yield 'dia comum' => ['2026-10-15 10:00:00', 15, '2026-11-15 10:00:00'];
        yield '31 de janeiro → fevereiro comum' => ['2027-01-31 08:30:00', 31, '2027-02-28 08:30:00'];
        yield '31 de janeiro → fevereiro bissexto' => ['2028-01-31 08:30:00', 31, '2028-02-29 08:30:00'];
        yield 'fevereiro curto volta ao dia 31 em março' => ['2027-02-28 08:30:00', 31, '2027-03-31 08:30:00'];
        yield '31 de março → 30 de abril' => ['2027-03-31 00:00:00', 31, '2027-04-30 00:00:00'];
        yield '30 de abril volta a 31 em maio' => ['2027-04-30 00:00:00', 31, '2027-05-31 00:00:00'];
        yield 'virada de ano' => ['2026-12-31 23:00:00', 31, '2027-01-31 23:00:00'];
        yield '29 de janeiro em ano comum' => ['2027-01-29 12:00:00', 29, '2027-02-28 12:00:00'];
    }

    #[Test]
    #[DataProvider('monthly')]
    public function monthly_period_keeps_the_anchor_day(string $start, int $anchor, string $expected): void
    {
        $this->assertSame($expected, BillingCycle::periodEnd(CarbonImmutable::parse($start), $anchor, 'month')->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function twelve_renewals_from_the_31st_follow_the_policy(): void
    {
        $start = CarbonImmutable::parse('2026-12-31 09:00:00');
        $anchor = BillingCycle::anchorDay($start);
        $ends = [];
        for ($i = 0; $i < 12; $i++) {
            $start = BillingCycle::periodEnd($start, $anchor, 'month');
            $ends[] = $start->format('m-d');
        }

        $this->assertSame(['01-31', '02-28', '03-31', '04-30', '05-31', '06-30', '07-31', '08-31', '09-30', '10-31', '11-30', '12-31'], $ends);
    }

    #[Test]
    public function yearly_period_handles_29_february(): void
    {
        $this->assertSame('2029-02-28', BillingCycle::periodEnd(CarbonImmutable::parse('2028-02-29'), 29, 'year')->toDateString());
        $this->assertSame('2027-10-16', BillingCycle::periodEnd(CarbonImmutable::parse('2026-10-16'), 16, 'year')->toDateString());
    }
}
