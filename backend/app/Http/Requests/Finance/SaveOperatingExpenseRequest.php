<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\OperatingExpenseCategory;
use App\Domain\Finance\OperatingExpenseLimits;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Criação e substituição (PUT) de custo operacional. */
final class SaveOperatingExpenseRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = app(TenantContext::class)->tenant()->today()->toDateString();

        return [
            'expense_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'category' => ['required', Rule::enum(OperatingExpenseCategory::class)],
            'description' => ['nullable', 'string', 'max:'.OperatingExpenseLimits::MAX_DESCRIPTION_LENGTH],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:'.OperatingExpenseLimits::MAX_AMOUNT],
            'fuel_liters' => [
                'nullable',
                Rule::prohibitedIf(fn (): bool => $this->input('category') !== OperatingExpenseCategory::Fuel->value),
                'decimal:0,3',
                'gt:0',
                'max:'.OperatingExpenseLimits::MAX_FUEL_LITERS,
            ],
            'tenant_id' => ['prohibited'],
            'profile_id' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public function expenseAttributes(): array
    {
        $data = $this->validated();
        $description = trim((string) ($data['description'] ?? ''));

        return [
            'expense_date' => $data['expense_date'],
            'category' => $data['category'],
            'description' => $description === '' ? null : $description,
            'amount' => (string) $data['amount'],
            'fuel_liters' => isset($data['fuel_liters']) ? (string) $data['fuel_liters'] : null,
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'expense_date' => 'data',
            'category' => 'categoria',
            'description' => 'descrição',
            'amount' => 'valor',
            'fuel_liters' => 'litros',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'expense_date.before_or_equal' => 'A data não pode estar no futuro.',
            'amount.gt' => 'Informe um valor maior que zero.',
            'fuel_liters.prohibited' => 'Litros só podem ser informados para combustível.',
        ];
    }
}
