<?php

namespace App\Http\Resources;

use App\Domain\Finance\Models\OperatingExpense;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin OperatingExpense */
final class OperatingExpenseResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'profile_id' => $this->profile_id,
            'expense_date' => $this->expense_date->toDateString(),
            'category' => $this->category->value,
            'description' => $this->description,
            'amount' => $this->amount,
            'fuel_liters' => $this->fuel_liters,
            'insurance_period' => $this->insurance_period?->value,
            'installment_number' => $this->installment_number,
            'installments_count' => $this->installments_count,
            'insurance' => $this->insuranceReference(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
