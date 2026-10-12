<?php

namespace App\Domain\Finance\DailyTarget;

/**
 * Resultado da Régua do Dia. Valores monetários arredondados a centavos;
 * null indica indicador não aplicável ao estado (ex.: meta ajustada sem dias).
 */
final readonly class DailyTargetResult
{
    /**
     * @param  array<string, string|null>  $components  Parcelas da necessidade mensal
     */
    public function __construct(
        public string $policyVersion,
        public DailyTargetStatus $status,
        public array $components,
        public string $monthlyNeed,
        public ?string $monthlyGrossEquivalent,
        public string $baseDailyTarget,
        public ?string $baseDailyTargetGross,
        public string $receivedMonth,
        public string $receivedBeforeToday,
        public string $receivedToday,
        public string $grossConvertedMonth,
        public string $remainingMonth,
        public int $plannedWorkdays,
        public int $workedDaysBeforeToday,
        public int $remainingPlannedDays,
        public ?string $adjustedDailyTarget,
        public ?string $remainingToday,
        public ?int $todayProgressPercent,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'policy_version' => $this->policyVersion,
            'status' => $this->status->value,
            'components' => $this->components,
            'monthly_need' => $this->monthlyNeed,
            'monthly_gross_equivalent' => $this->monthlyGrossEquivalent,
            'base_daily_target' => $this->baseDailyTarget,
            'base_daily_target_gross' => $this->baseDailyTargetGross,
            'received_month' => $this->receivedMonth,
            'received_before_today' => $this->receivedBeforeToday,
            'received_today' => $this->receivedToday,
            'gross_converted_month' => $this->grossConvertedMonth,
            'remaining_month' => $this->remainingMonth,
            'planned_workdays' => $this->plannedWorkdays,
            'worked_days_before_today' => $this->workedDaysBeforeToday,
            'remaining_planned_days' => $this->remainingPlannedDays,
            'adjusted_daily_target' => $this->adjustedDailyTarget,
            'remaining_today' => $this->remainingToday,
            'today_progress_percent' => $this->todayProgressPercent,
        ];
    }
}
