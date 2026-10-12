<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\ExpenseType;
use App\Domain\Finance\Enums\PersonalExpenseCategory;
use App\Domain\Finance\FinancialSettingsLimits as Limits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Despesa pessoal (M06): criação e substituição. */
final class SavePersonalExpenseRequest extends FormRequest
{
    private const MAX_DESCRIPTION = 255;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $category = PersonalExpenseCategory::tryFrom((string) $this->input('category'));

        return [
            'category' => ['required', Rule::enum(PersonalExpenseCategory::class)],
            'subcategory' => ['required', 'string', Rule::in($category?->subcategories() ?? [])],
            'description' => ['nullable', 'string', 'max:'.self::MAX_DESCRIPTION],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'expense_type' => ['required', Rule::enum(ExpenseType::class)],
            'is_recurring' => ['required', 'boolean'],
            'due_day' => ['required', 'integer', 'between:1,31'],
            'start_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['nullable', 'date_format:Y-m', 'after_or_equal:start_month', Rule::prohibitedIf(! $this->boolean('is_recurring'))],
            'tenant_id' => ['prohibited'],
            'profile_id' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public function expenseAttributes(): array
    {
        $data = $this->validated();
        $start = $data['start_month'].'-01';
        $description = trim((string) ($data['description'] ?? ''));

        return [
            'category' => $data['category'],
            'subcategory' => $data['subcategory'],
            'description' => $description === '' ? null : $description,
            'amount' => (string) $data['amount'],
            'expense_type' => $data['expense_type'],
            'is_recurring' => (bool) $data['is_recurring'],
            'due_day' => (int) $data['due_day'],
            'start_month' => $start,
            // Pontual vale somente no mês de início.
            'end_month' => $data['is_recurring']
                ? (isset($data['end_month']) ? $data['end_month'].'-01' : null)
                : $start,
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'category' => 'categoria',
            'subcategory' => 'subcategoria',
            'description' => 'descrição',
            'amount' => 'valor',
            'expense_type' => 'tipo',
            'is_recurring' => 'recorrência',
            'due_day' => 'dia do vencimento',
            'start_month' => 'mês de início',
            'end_month' => 'mês final',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'subcategory.in' => 'Escolha uma subcategoria da categoria selecionada.',
            'end_month.prohibited' => 'Despesa pontual não tem mês final.',
            'end_month.after_or_equal' => 'O mês final deve ser igual ou posterior ao mês de início.',
        ];
    }
}
