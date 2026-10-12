<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\FinancialSettingsLimits as Limits;

/**
 * Parâmetros da Régua do Dia para uma competência ("month", padrão: mês
 * corrente). Valem dali em diante até a próxima alteração.
 */
final class SaveFinancialSettingsRequest extends MonthPeriodRequest
{
    private const MONEY_FIELDS = [
        'personal_expenses_monthly',
        'debt_installments_monthly',
        'operating_costs_monthly',
        'taxes_monthly',
    ];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $money = ['nullable', 'decimal:0,2', 'min:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT];

        return [
            ...parent::rules(),
            'desired_income' => ['required', 'decimal:0,2', 'min:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'include_personal_expenses' => ['required', 'boolean'],
            ...array_fill_keys(self::MONEY_FIELDS, $money),
            'reserve_percentage' => ['required', 'decimal:0,2', 'min:0', 'max:'.Limits::MAX_PERCENT],
            'platform_rate' => ['required', 'decimal:0,2', 'min:0', 'lt:'.Limits::MAX_PERCENT],
            'planned_workdays' => ['required', 'integer', 'between:'.Limits::MIN_WORKDAYS.','.Limits::MAX_WORKDAYS],
        ];
    }

    /** @return array<string, mixed> */
    public function settingsAttributes(): array
    {
        $data = $this->validated();

        $attributes = [
            'desired_income' => (string) $data['desired_income'],
            'include_personal_expenses' => (bool) $data['include_personal_expenses'],
            'reserve_percentage' => (string) $data['reserve_percentage'],
            'platform_rate' => (string) $data['platform_rate'],
            'planned_workdays' => (int) $data['planned_workdays'],
        ];

        foreach (self::MONEY_FIELDS as $field) {
            $attributes[$field] = (string) ($data[$field] ?? '0');
        }

        return $attributes;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'desired_income' => 'renda desejada',
            'include_personal_expenses' => 'incluir despesas pessoais',
            'personal_expenses_monthly' => 'despesas pessoais',
            'debt_installments_monthly' => 'parcelas de dívidas',
            'operating_costs_monthly' => 'custos do veículo',
            'taxes_monthly' => 'tributos',
            'reserve_percentage' => 'reserva',
            'platform_rate' => 'taxa da plataforma',
            'planned_workdays' => 'dias de trabalho',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['platform_rate.lt' => 'A taxa da plataforma deve ser menor que 100%.'];
    }
}
