<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\OperatingExpenseCategory;
use Illuminate\Validation\Rule;

/** Listagem de custos: competência + filtro opcional por categoria. */
final class OperatingExpenseIndexRequest extends MonthPeriodRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'category' => ['sometimes', Rule::enum(OperatingExpenseCategory::class)],
        ];
    }

    public function category(): ?OperatingExpenseCategory
    {
        $category = $this->validated('category');

        return $category === null ? null : OperatingExpenseCategory::from($category);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [...parent::attributes(), 'category' => 'categoria'];
    }
}
