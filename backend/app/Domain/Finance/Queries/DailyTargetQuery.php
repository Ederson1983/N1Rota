<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\DailyTarget\DailyTargetCalculator;
use App\Domain\Finance\DailyTarget\DailyTargetInput;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\FinancialSettings;
use App\Domain\Finance\MonthPeriod;
use Carbon\CarbonImmutable;

/**
 * Monta as entradas da Régua do Dia a partir dos dados persistidos:
 * parâmetros vigentes na competência e ganhos do perfil, com "hoje" no fuso
 * do tenant. Retorna null quando o perfil ainda não configurou a Régua.
 */
final class DailyTargetQuery
{
    public function __construct(
        private readonly DailyTargetCalculator $calculator,
        private readonly MonthlyCommitments $commitments,
    ) {}

    public function forProfile(
        DriverProfile $profile,
        MonthPeriod $period,
        CarbonImmutable $today,
    ): ?DailyTargetEvaluation {
        $settings = FinancialSettings::effectiveFor($profile, $period);

        if ($settings === null) {
            return null;
        }

        $isCurrentMonth = $today->betweenIncluded($period->start, $period->end);
        $yesterday = $isCurrentMonth ? $today->subDay() : $period->end;

        $before = EarningTotals::forPeriod($profile, $period->start, $yesterday);
        $todayTotals = $isCurrentMonth
            ? EarningTotals::forPeriod($profile, $today, $today)
            : null;

        $commitments = $this->commitments->resolve($profile, $period, $settings);

        $input = new DailyTargetInput(
            desiredIncome: $settings->desired_income,
            includePersonalExpenses: $settings->include_personal_expenses,
            personalExpenses: $commitments['values']['personal_expenses'],
            debtInstallments: $commitments['values']['debt_installments'],
            operatingCosts: $commitments['values']['operating_costs'],
            taxes: $commitments['values']['taxes'],
            reservePercentage: $settings->reserve_percentage,
            platformRate: $settings->platform_rate,
            plannedWorkdays: $settings->planned_workdays,
            netReceivedBeforeToday: $before->netReceived,
            grossAmountBeforeToday: $before->grossAmount,
            netReceivedToday: $todayTotals->netReceived ?? '0',
            grossAmountToday: $todayTotals->grossAmount ?? '0',
            workedDaysBeforeToday: $before->workedDays,
            calendarDaysRemaining: $isCurrentMonth ? (int) $today->diffInDays($period->end) + 1 : 0,
        );

        return new DailyTargetEvaluation($settings, $this->calculator->calculate($input), $commitments['sources']);
    }
}
