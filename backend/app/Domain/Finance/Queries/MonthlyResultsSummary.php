<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\FinancialSettings;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Vehicle\Models\MaintenanceRecord;
use App\Domain\Vehicle\Models\RentalPayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Resultado financeiro de uma competência (Dashboard M01 e Relatórios M12).
 * Usa somente valores lançados (realizados ou previstos no mês), sem as
 * estimativas da Régua:
 *
 *   custos do trabalho  = custos operacionais + manutenção + aluguel pago
 *   resultado operacional = recebido líquido − custos do trabalho
 *   saldo final         = resultado operacional − despesas pessoais previstas − parcelas do mês
 *                         (Rota Livre: ganho − custo − despesas − parcelas)
 */
final class MonthlyResultsSummary
{
    public function __construct(
        private readonly PersonalExpenseMonth $personalExpenses,
        private readonly DebtPortfolio $debts,
    ) {}

    /** @return array<string, mixed> */
    public function forProfile(DriverProfile $profile, MonthPeriod $period, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $rate = FinancialSettings::effectiveFor($profile, $period)?->platform_rate;
        $earnings = EarningTotals::forPeriod($profile, $period->start, $period->end);
        $costs = OperatingExpenseTotals::forPeriod($profile, $period->start, $period->end);
        $maintenance = $this->sumInPeriod(MaintenanceRecord::class, 'cost', 'service_date', $profile, $period);
        $rental = $this->sumInPeriod(RentalPayment::class, 'amount', 'period_start', $profile, $period);
        $personal = $this->personalExpenses->summary($this->personalExpenses->items($profile, $period, $today));
        $debts = $this->debts->summary($profile, $period, $today);

        $received = $earnings->receivedNet($rate);
        $workCosts = Decimal::add($costs->amountTotal, $maintenance, $rental);
        $operatingResult = Decimal::sub($received, $workCosts);
        $finalBalance = Decimal::sub(Decimal::sub($operatingResult, $personal['planned_total']), $debts['month_due_total']);

        return [
            'costs' => [
                'entries_count' => $costs->entriesCount,
                'amount_total' => $costs->amountTotal,
                'fuel_liters' => $costs->fuelLiters,
                'by_category' => $costs->byCategory,
            ],
            'vehicle' => [
                'maintenance_total' => Decimal::round($maintenance),
                'rental_paid_total' => Decimal::round($rental),
            ],
            'personal_expenses' => $personal,
            'debts' => $debts,
            'results' => [
                'platform_rate_configured' => $rate !== null,
                'received_net' => Decimal::round($received),
                'unconverted_gross_amount' => $rate === null ? $earnings->grossAmount : '0.00',
                'work_costs_total' => Decimal::round($workCosts),
                'operating_result' => Decimal::round($operatingResult),
                'operating_result_per_km' => Decimal::isZero($earnings->distanceKm)
                    ? null
                    : Decimal::round(Decimal::div($operatingResult, $earnings->distanceKm)),
                'final_balance' => Decimal::round($finalBalance),
            ],
        ];
    }

    /** @param  class-string<Model>  $model */
    private function sumInPeriod(string $model, string $column, string $dateColumn, DriverProfile $profile, MonthPeriod $period): string
    {
        return (string) ($model::query()
            ->where('profile_id', $profile->getKey())
            ->whereBetween($dateColumn, [$period->start->toDateString(), $period->end->toDateString()])
            ->sum($column) ?: '0');
    }
}
