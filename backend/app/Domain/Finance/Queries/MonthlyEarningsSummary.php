<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Enums\AmountBasis;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Money;
use App\Domain\Finance\MonthPeriod;
use Illuminate\Database\Eloquent\Builder;

/**
 * Indicadores de ganhos de um perfil em uma competência (base do Dashboard).
 *
 * Somatórios executados no PostgreSQL sobre NUMERIC (exatos) e sempre sob o
 * escopo do tenant. "received_total" = valor + gorjetas, equivalente ao
 * "ganho" do Rota Livre (g.val + g.gort). Totais por base (líquido/bruto)
 * são expostos separadamente para não misturar semânticas (doc. mestre §10.1).
 */
final class MonthlyEarningsSummary
{
    private const DISTANCE_SCALE = 3;

    /** @return array<string, mixed> */
    public function forProfile(DriverProfile $profile, MonthPeriod $period): array
    {
        $totals = $this->baseQuery($profile, $period)
            ->toBase()
            ->selectRaw('count(*) as entries_count')
            ->selectRaw('count(distinct work_date) as worked_days')
            ->selectRaw('sum(amount) as amount_total')
            ->selectRaw('sum(tips) as tips_total')
            ->selectRaw('sum(amount + tips) as received_total')
            ->selectRaw('sum(amount) filter (where amount_basis = ?) as net_amount_total', [AmountBasis::Net->value])
            ->selectRaw('sum(amount) filter (where amount_basis = ?) as gross_amount_total', [AmountBasis::Gross->value])
            ->selectRaw('sum(rides_count) as rides_count')
            ->selectRaw('sum(distance_km) as distance_km')
            ->selectRaw('sum(worked_minutes) as worked_minutes')
            ->first();

        $byPlatform = $this->baseQuery($profile, $period)
            ->toBase()
            ->select('platform')
            ->selectRaw('count(*) as entries_count')
            ->selectRaw('sum(amount + tips) as received_total')
            ->groupBy('platform')
            ->orderBy('platform')
            ->get();

        return [
            'period' => [
                'month' => $period->month(),
                'start' => $period->start->toDateString(),
                'end' => $period->end->toDateString(),
            ],
            'totals' => [
                'entries_count' => (int) $totals->entries_count,
                'worked_days' => (int) $totals->worked_days,
                'amount_total' => Money::normalize($totals->amount_total),
                'tips_total' => Money::normalize($totals->tips_total),
                'received_total' => Money::normalize($totals->received_total),
                'rides_count' => (int) $totals->rides_count,
                'distance_km' => Money::normalize($totals->distance_km, self::DISTANCE_SCALE),
                'worked_minutes' => (int) $totals->worked_minutes,
            ],
            'by_amount_basis' => [
                AmountBasis::Net->value => Money::normalize($totals->net_amount_total),
                AmountBasis::Gross->value => Money::normalize($totals->gross_amount_total),
            ],
            'by_platform' => $byPlatform->map(fn (object $row): array => [
                'platform' => $row->platform,
                'entries_count' => (int) $row->entries_count,
                'received_total' => Money::normalize($row->received_total),
            ])->all(),
        ];
    }

    /** @return Builder<Earning> */
    private function baseQuery(DriverProfile $profile, MonthPeriod $period): Builder
    {
        return Earning::query()
            ->whereBelongsTo($profile, 'profile')
            ->whereBetween('work_date', [$period->start->toDateString(), $period->end->toDateString()]);
    }
}
