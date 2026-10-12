<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Enums\AmountBasis;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Models\FinancialGoals;
use App\Domain\Finance\Models\FinancialSettings;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Finance\PlatformFee;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Progresso das metas (M04) de um perfil em uma competência.
 *
 * "Recebido" é sempre líquido: lançamentos brutos são convertidos pela taxa
 * configurada na Régua do Dia. Sem taxa configurada, valores brutos não são
 * somados (e são informados em unconverted_gross_amount) — nunca tratados
 * como se fossem líquidos.
 */
final class GoalProgressQuery
{
    private const DAYS_PER_WEEK = 7;

    private const RECENT_WEEKS = 4;

    public const REASON_PLATFORM_RATE = 'platform_rate_not_configured';

    public const REASON_PERSONAL_EXPENSES = 'requires_personal_expenses_module';

    /** @return array<string, mixed> */
    public function forProfile(DriverProfile $profile, MonthPeriod $period, CarbonImmutable $today): array
    {
        $goals = FinancialGoals::effectiveFor($profile, $period);
        $rate = FinancialSettings::effectiveFor($profile, $period)?->platform_rate;

        $isCurrentMonth = $today->betweenIncluded($period->start, $period->end);
        $reference = $isCurrentMonth ? $today : $period->end;
        $weekStart = $reference->startOfWeek(CarbonInterface::MONDAY);
        $weekEnd = $weekStart->addDays(self::DAYS_PER_WEEK - 1);

        $month = EarningTotals::forPeriod($profile, $period->start, $period->end);
        $costs = OperatingExpenseTotals::forPeriod($profile, $period->start, $period->end);
        $received = $month->receivedNet($rate);
        $daily = $this->dailyReceived(
            $profile,
            $weekStart->subWeeks(self::RECENT_WEEKS - 1),
            $weekEnd,
            $rate,
        );

        $weekReceived = $this->sumRange($daily, $weekStart, $weekEnd);
        $todayReceived = $isCurrentMonth ? ($daily[$today->toDateString()] ?? '0') : null;
        $operatingResult = Decimal::sub($received, $costs->amountTotal);

        return [
            'effective_from' => $goals?->effective_from->format('Y-m'),
            'targets' => $this->targets($goals),
            'platform_rate_configured' => $rate !== null,
            'unconverted_gross_amount' => $rate === null ? $month->grossAmount : '0.00',
            'monthly' => [
                $this->metric('received', $goals?->monthly_received, Decimal::round($received)),
                $this->metric(
                    'gross_revenue',
                    $goals?->monthly_gross_revenue,
                    $rate === null ? null : Decimal::round($this->grossRevenue($month, $rate)),
                    $rate === null ? self::REASON_PLATFORM_RATE : null,
                ),
                $this->metric('operating_result', $goals?->monthly_operating_result, Decimal::round($operatingResult)),
                $this->metric('distance_km', $goals?->monthly_distance_km, $month->distanceKm),
                $this->metric('rides', $goals?->monthly_rides, (string) $month->rides),
                $this->metric('worked_minutes', $goals?->monthly_worked_minutes, (string) $month->workedMinutes),
                $this->metric('savings', $goals?->monthly_savings, null, self::REASON_PERSONAL_EXPENSES),
            ],
            'week' => [
                'start' => $weekStart->toDateString(),
                'end' => $weekEnd->toDateString(),
                ...$this->metric('received', $goals?->weekly_received, Decimal::round($weekReceived)),
            ],
            'today' => $todayReceived === null ? null : [
                'date' => $today->toDateString(),
                ...$this->metric('received', $goals?->daily_received, Decimal::round($todayReceived)),
            ],
            'week_days' => $this->weekDays($daily, $weekStart, $today, $goals?->daily_received),
            'recent_weeks' => $this->recentWeeks($daily, $weekStart),
        ];
    }

    private function received(string $net, string $gross, ?string $rate): string
    {
        return $rate === null ? $net : Decimal::add($net, PlatformFee::netOf($gross, $rate));
    }

    /** Faturamento bruto: brutos + líquidos convertidos; gorjetas não sofrem taxa. */
    private function grossRevenue(EarningTotals $totals, string $rate): string
    {
        $netWithoutTips = Decimal::sub($totals->netReceived, $totals->tips);

        return Decimal::add($totals->grossAmount, PlatformFee::grossOf($netWithoutTips, $rate), $totals->tips);
    }

    /** @return array<string, mixed> */
    private function metric(string $key, string|int|null $target, ?string $actual, ?string $unavailableReason = null): array
    {
        $target = $target === null ? null : (string) $target;

        return [
            'metric' => $key,
            'target' => $target,
            'actual' => $actual,
            'progress_percent' => $target === null || $actual === null ? null : $this->percent($actual, $target),
            'unavailable_reason' => $actual === null ? $unavailableReason : null,
        ];
    }

    private function percent(string $actual, string $target): int
    {
        $ratio = Decimal::div(Decimal::maxZero($actual), $target);

        return (int) bcmul($ratio, '100', 0);
    }

    /** @return array<string, string> Data (Y-m-d) → recebido líquido do dia */
    private function dailyReceived(DriverProfile $profile, CarbonImmutable $from, CarbonImmutable $to, ?string $rate): array
    {
        return Earning::query()
            ->whereBelongsTo($profile, 'profile')
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->select('work_date')
            ->selectRaw(
                'coalesce(sum(amount) filter (where amount_basis = ?), 0) + coalesce(sum(tips), 0) as net_received',
                [AmountBasis::Net->value],
            )
            ->selectRaw('coalesce(sum(amount) filter (where amount_basis = ?), 0) as gross_amount', [AmountBasis::Gross->value])
            ->groupBy('work_date')
            ->get()
            ->mapWithKeys(fn (object $row): array => [
                (string) $row->work_date => $this->received((string) $row->net_received, (string) $row->gross_amount, $rate),
            ])
            ->all();
    }

    /** @param  array<string, string>  $daily */
    private function sumRange(array $daily, CarbonImmutable $from, CarbonImmutable $to): string
    {
        $total = '0';

        foreach ($daily as $date => $amount) {
            if ($date >= $from->toDateString() && $date <= $to->toDateString()) {
                $total = Decimal::add($total, $amount);
            }
        }

        return $total;
    }

    /**
     * @param  array<string, string>  $daily
     * @return list<array<string, mixed>>
     */
    private function weekDays(array $daily, CarbonImmutable $weekStart, CarbonImmutable $today, ?string $dailyTarget): array
    {
        $days = [];

        for ($offset = 0; $offset < self::DAYS_PER_WEEK; $offset++) {
            $date = $weekStart->addDays($offset);
            $received = $daily[$date->toDateString()] ?? '0';

            $days[] = [
                'date' => $date->toDateString(),
                'received' => Decimal::round($received),
                'is_today' => $date->equalTo($today),
                'met_daily_goal' => $dailyTarget !== null && Decimal::compare($received, $dailyTarget) >= 0,
            ];
        }

        return $days;
    }

    /**
     * @param  array<string, string>  $daily
     * @return list<array<string, string>>
     */
    private function recentWeeks(array $daily, CarbonImmutable $currentWeekStart): array
    {
        $weeks = [];

        for ($index = self::RECENT_WEEKS - 1; $index >= 0; $index--) {
            $start = $currentWeekStart->subWeeks($index);
            $end = $start->addDays(self::DAYS_PER_WEEK - 1);

            $weeks[] = [
                'start' => $start->toDateString(),
                'end' => $end->toDateString(),
                'received' => Decimal::round($this->sumRange($daily, $start, $end)),
            ];
        }

        return $weeks;
    }

    /** @return array<string, string|int|null> */
    private function targets(?FinancialGoals $goals): array
    {
        return collect(FinancialGoals::TARGETS)
            ->mapWithKeys(fn (string $target): array => [$target => $goals?->{$target}])
            ->all();
    }
}
