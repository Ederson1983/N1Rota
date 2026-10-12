<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\MeiRecord;
use App\Domain\Finance\MonthPeriod;
use Carbon\CarbonImmutable;

/**
 * Relatório mensal (M12): consolida ganhos, custos, despesas, dívidas e MEI
 * da competência, com indicadores de desempenho e comparação com o mês
 * anterior. Despesas e parcelas são da própria competência (o Rota Livre
 * usava sempre as atuais — auditoria L13).
 */
final class MonthlyReport
{
    private const MINUTES_PER_HOUR = '60';

    public function __construct(
        private readonly MonthlyEarningsSummary $earnings,
        private readonly MonthlyResultsSummary $results,
    ) {}

    /** @return array<string, mixed> */
    public function forProfile(DriverProfile $profile, MonthPeriod $period, CarbonImmutable $today): array
    {
        $current = $this->snapshot($profile, $period, $today);
        $previousPeriod = MonthPeriod::containing($period->start->subMonth());
        $previous = $this->snapshot($profile, $previousPeriod, $today);

        return [
            ...$current,
            'mei' => $this->mei($period),
            'comparison' => [
                'previous_month' => $previousPeriod->month(),
                'metrics' => collect(['received_net', 'work_costs_total', 'operating_result', 'final_balance'])
                    ->map(fn (string $metric): array => $this->delta(
                        $metric,
                        $current['results'][$metric],
                        $previous['results'][$metric],
                    ))
                    ->all(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(DriverProfile $profile, MonthPeriod $period, CarbonImmutable $today): array
    {
        $earnings = $this->earnings->forProfile($profile, $period);
        $results = $this->results->forProfile($profile, $period, $today);

        return [
            ...$earnings,
            ...$results,
            'kpis' => $this->kpis($earnings['totals'], $results['results']['received_net'], $results['results']['operating_result']),
        ];
    }

    /** @return array<string, string|null> */
    private function kpis(array $totals, string $received, string $result): array
    {
        $ratio = fn (string $value, string $divisor): ?string => Decimal::isZero($divisor) ? null : Decimal::round(Decimal::div($value, $divisor));
        $hours = Decimal::div((string) $totals['worked_minutes'], self::MINUTES_PER_HOUR);

        return [
            'received_per_ride' => $ratio($received, (string) $totals['rides_count']),
            'received_per_hour' => $ratio($received, $hours),
            'received_per_km' => $ratio($received, $totals['distance_km']),
            'received_per_worked_day' => $ratio($received, (string) $totals['worked_days']),
            'result_per_hour' => $ratio($result, $hours),
        ];
    }

    /** @return array<string, mixed> */
    private function delta(string $metric, string $current, string $previous): array
    {
        $difference = Decimal::sub($current, $previous);

        return [
            'metric' => $metric,
            'current' => $current,
            'previous' => $previous,
            'difference' => Decimal::round($difference),
            'percent' => Decimal::isZero($previous)
                ? null
                : (int) bcmul(Decimal::div($difference, ltrim($previous, '-')), '100', 0),
        ];
    }

    /** @return array<string, string>|null */
    private function mei(MonthPeriod $period): ?array
    {
        $record = MeiRecord::query()->where('competence', $period->start->toDateString())->first();

        return $record === null ? null : [
            'gross_revenue' => $record->gross_revenue,
            'das_amount' => $record->das_amount,
            'das_paid' => $record->das_paid_at !== null ? 'yes' : 'no',
            'platform_withholding' => $record->platform_withholding,
        ];
    }
}
