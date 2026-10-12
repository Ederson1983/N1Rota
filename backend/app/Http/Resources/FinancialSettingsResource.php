<?php

namespace App\Http\Resources;

use App\Domain\Finance\Models\FinancialSettings;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin FinancialSettings */
final class FinancialSettingsResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'effective_from' => $this->effective_from->format('Y-m'),
            'desired_income' => $this->desired_income,
            'include_personal_expenses' => $this->include_personal_expenses,
            'personal_expenses_monthly' => $this->personal_expenses_monthly,
            'debt_installments_monthly' => $this->debt_installments_monthly,
            'operating_costs_monthly' => $this->operating_costs_monthly,
            'taxes_monthly' => $this->taxes_monthly,
            'reserve_percentage' => $this->reserve_percentage,
            'platform_rate' => $this->platform_rate,
            'planned_workdays' => $this->planned_workdays,
        ];
    }
}
