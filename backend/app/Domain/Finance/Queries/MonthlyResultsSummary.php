<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\FinancialSettings;
use App\Domain\Finance\MonthPeriod;

/**
 * Custos operacionais e resultado operacional do mês para o Dashboard (M01).
 *
 *   resultado operacional = recebido líquido − custos operacionais lançados
 *   resultado por km      = resultado operacional / km rodados   (Rota Livre: (ganho − custo) / km)
 *
 * Despesas pessoais e parcelas entram com os módulos M06/M07 (F2).
 */
final class MonthlyResultsSummary
{
    /** @return array<string, mixed> */
    public function forProfile(DriverProfile $profile, MonthPeriod $period): array
    {
        $rate = FinancialSettings::effectiveFor($profile, $period)?->platform_rate;
        $earnings = EarningTotals::forPeriod($profile, $period->start, $period->end);
        $costs = OperatingExpenseTotals::forPeriod($profile, $period->start, $period->end);

        $received = $earnings->receivedNet($rate);
        $result = Decimal::sub($received, $costs->amountTotal);

        return [
            'costs' => [
                'entries_count' => $costs->entriesCount,
                'amount_total' => $costs->amountTotal,
                'fuel_liters' => $costs->fuelLiters,
                'by_category' => $costs->byCategory,
            ],
            'results' => [
                'platform_rate_configured' => $rate !== null,
                'received_net' => Decimal::round($received),
                'unconverted_gross_amount' => $rate === null ? $earnings->grossAmount : '0.00',
                'operating_result' => Decimal::round($result),
                'operating_result_per_km' => Decimal::isZero($earnings->distanceKm)
                    ? null
                    : Decimal::round(Decimal::div($result, $earnings->distanceKm)),
            ],
        ];
    }
}
