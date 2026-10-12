<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

/** Lançamento mensal do MEI (M11): faturamento, DAS e retenções. */
final class SaveMeiRecordRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $money = ['decimal:0,2', 'min:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT];
        $today = app(TenantContext::class)->tenant()->today()->toDateString();

        return [
            'gross_revenue' => ['required', ...$money],
            'das_amount' => ['nullable', ...$money],
            'das_paid_at' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'platform_withholding' => ['nullable', ...$money],
        ];
    }

    /** @return array<string, mixed> */
    public function recordAttributes(): array
    {
        $data = $this->validated();

        return [
            'gross_revenue' => (string) $data['gross_revenue'],
            'das_amount' => (string) ($data['das_amount'] ?? '0'),
            'das_paid_at' => $data['das_paid_at'] ?? null,
            'platform_withholding' => (string) ($data['platform_withholding'] ?? '0'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'gross_revenue' => 'faturamento bruto',
            'das_amount' => 'valor do DAS',
            'das_paid_at' => 'data de pagamento do DAS',
            'platform_withholding' => 'retenção das plataformas',
        ];
    }
}
