<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Finance\Models\FinancialGoals;

/**
 * Metas de uma competência ("month", padrão: mês corrente). Campo ausente ou
 * null = meta não definida.
 */
final class SaveFinancialGoalsRequest extends MonthPeriodRequest
{
    private const INTEGER_TARGETS = ['monthly_rides', 'monthly_worked_minutes'];

    private const DISTANCE_TARGET = 'monthly_distance_km';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $rules = parent::rules();
        $max = 'max:'.Limits::MAX_MONTHLY_AMOUNT;

        foreach (FinancialGoals::TARGETS as $target) {
            $rules[$target] = match (true) {
                $this->isInteger($target) => ['nullable', 'integer', 'min:1', $max],
                $target === self::DISTANCE_TARGET => ['nullable', 'decimal:0,3', 'gt:0', $max],
                default => ['nullable', 'decimal:0,2', 'gt:0', $max],
            };
        }

        return $rules;
    }

    /** @return array<string, string|int|null> */
    public function goalAttributes(): array
    {
        $data = $this->validated();
        $attributes = [];

        foreach (FinancialGoals::TARGETS as $target) {
            $value = $data[$target] ?? null;

            $attributes[$target] = match (true) {
                $value === null => null,
                $this->isInteger($target) => (int) $value,
                default => (string) $value,
            };
        }

        return $attributes;
    }

    private function isInteger(string $target): bool
    {
        return in_array($target, self::INTEGER_TARGETS, true);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'monthly_received' => 'meta de recebido no mês',
            'monthly_gross_revenue' => 'meta de faturamento bruto',
            'monthly_operating_result' => 'meta de resultado líquido',
            'monthly_distance_km' => 'meta de km',
            'monthly_rides' => 'meta de corridas',
            'monthly_worked_minutes' => 'meta de horas',
            'monthly_savings' => 'meta de economia',
            'weekly_received' => 'meta semanal',
            'daily_received' => 'meta diária',
        ];
    }
}
