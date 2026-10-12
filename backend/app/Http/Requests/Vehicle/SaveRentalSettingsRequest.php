<?php

namespace App\Http\Requests\Vehicle;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Http\Requests\Finance\MonthPeriodRequest;

/** Configuração do aluguel semanal (M08) para a competência informada. */
final class SaveRentalSettingsRequest extends MonthPeriodRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $money = ['decimal:0,2', 'min:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT];

        return [
            ...parent::rules(),
            'weekly_amount' => ['required', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'workdays_per_week' => ['required', 'integer', 'between:1,7'],
            'daily_fuel_estimate' => ['nullable', ...$money],
            'other_monthly_costs' => ['nullable', ...$money],
        ];
    }

    /** @return array<string, mixed> */
    public function settingsAttributes(): array
    {
        $data = $this->validated();

        return [
            'weekly_amount' => (string) $data['weekly_amount'],
            'workdays_per_week' => (int) $data['workdays_per_week'],
            'daily_fuel_estimate' => (string) ($data['daily_fuel_estimate'] ?? '0'),
            'other_monthly_costs' => (string) ($data['other_monthly_costs'] ?? '0'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'weekly_amount' => 'valor semanal',
            'workdays_per_week' => 'dias trabalhados por semana',
            'daily_fuel_estimate' => 'combustível por dia',
            'other_monthly_costs' => 'outros custos',
        ];
    }
}
