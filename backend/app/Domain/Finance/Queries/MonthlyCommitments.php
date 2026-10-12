<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\FinancialSettings;
use App\Domain\Finance\Models\MeiRecord;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Vehicle\Models\RentalSettings;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\Vehicle\VehicleCosts;

/**
 * Compromissos mensais da Régua do Dia (REG-D2): cada componente usa o dado
 * estruturado do módulo correspondente quando existir; caso contrário, a
 * estimativa digitada nos parâmetros. Os dois nunca são somados.
 *
 *   despesas pessoais  ← M06 (total previsto do mês)       | estimativa
 *   parcelas           ← M07 (parcelas que vencem no mês)    | estimativa
 *   custos do veículo  ← M10 (carro próprio) / M08 (alugado) | estimativa
 *   tributos           ← M11 (DAS da competência)            | estimativa
 */
final class MonthlyCommitments
{
    public const SOURCE_STRUCTURED = 'structured';

    public const SOURCE_ESTIMATE = 'estimate';

    public function __construct(
        private readonly PersonalExpenseMonth $personalExpenses,
        private readonly DebtPortfolio $debts,
    ) {}

    /** @return array{values: array<string, string>, sources: array<string, string>} */
    public function resolve(DriverProfile $profile, MonthPeriod $period, FinancialSettings $settings): array
    {
        $resolved = [
            'personal_expenses' => [$this->personalExpenses->plannedTotal($profile, $period), $settings->personal_expenses_monthly],
            'debt_installments' => [$this->debts->monthInstallmentsTotal($profile, $period), $settings->debt_installments_monthly],
            'operating_costs' => [$this->vehicleCosts($profile, $period), $settings->operating_costs_monthly],
            'taxes' => [$this->taxes($period), $settings->taxes_monthly],
        ];

        $values = [];
        $sources = [];

        foreach ($resolved as $component => [$structured, $estimate]) {
            $values[$component] = $structured ?? $estimate;
            $sources[$component] = $structured === null ? self::SOURCE_ESTIMATE : self::SOURCE_STRUCTURED;
        }

        return ['values' => $values, 'sources' => $sources];
    }

    private function vehicleCosts(DriverProfile $profile, MonthPeriod $period): ?string
    {
        if ($profile->profile_type === ProfileType::Renter) {
            $rental = RentalSettings::effectiveFor($profile, $period);

            return $rental === null ? null : VehicleCosts::rental($rental)['total'];
        }

        $vehicle = Vehicle::query()->where('profile_id', $profile->getKey())->first();

        return $vehicle === null ? null : VehicleCosts::owner($vehicle)['total'];
    }

    private function taxes(MonthPeriod $period): ?string
    {
        return MeiRecord::query()->where('competence', $period->start->toDateString())->value('das_amount');
    }
}
