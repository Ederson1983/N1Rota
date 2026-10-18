<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\InsurancePeriod;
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
            // Seguro do veículo: periodicidade obrigatória; parcela X de N só no anual.
            'insurance_period' => [
                Rule::requiredIf($this->isInsurance()),
                Rule::prohibitedIf(! $this->isInsurance()),
                'nullable',
                Rule::enum(InsurancePeriod::class),
            ],
            'installments_count' => [
                Rule::prohibitedIf(! $this->isInsurance() || $this->input('insurance_period') !== InsurancePeriod::Annual->value),
                'nullable',
                'required_with:installment_number',
                'integer',
                'between:2,'.self::MAX_INSTALLMENTS,
            ],
            'installment_number' => [
                Rule::prohibitedIf(! $this->isInsurance() || $this->input('insurance_period') !== InsurancePeriod::Annual->value),
                'nullable',
                'required_with:installments_count',
                'integer',
                'min:1',
                'lte:installments_count',
            ],
            'tenant_id' => ['prohibited'],
            'profile_id' => ['prohibited'],
        ];
    }

    /** Parcelamento máximo aceito para o seguro anual. */
    public const MAX_INSTALLMENTS = 12;

    private function isInsurance(): bool
    {
        return $this->input('category') === OperatingExpenseCategory::VehicleInsurance->value;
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
            'insurance_period' => $data['insurance_period'] ?? null,
            'installment_number' => isset($data['installment_number']) ? (int) $data['installment_number'] : null,
            'installments_count' => isset($data['installments_count']) ? (int) $data['installments_count'] : null,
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
            'insurance_period' => 'periodicidade do seguro',
            'installment_number' => 'número da parcela',
            'installments_count' => 'total de parcelas',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'expense_date.before_or_equal' => 'A data não pode estar no futuro.',
            'amount.gt' => 'Informe um valor maior que zero.',
            'fuel_liters.prohibited' => 'Litros só podem ser informados para combustível.',
            'insurance_period.required' => 'Informe se o seguro é mensal ou anual.',
            'insurance_period.prohibited' => 'A periodicidade só vale para o seguro do veículo.',
            'installments_count.prohibited' => 'Parcelas só se aplicam ao seguro anual.',
            'installment_number.prohibited' => 'Parcelas só se aplicam ao seguro anual.',
            'installment_number.lte' => 'A parcela não pode ser maior que o total de parcelas.',
        ];
    }
}
