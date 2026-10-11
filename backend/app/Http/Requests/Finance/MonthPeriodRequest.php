<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\MonthPeriod;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Competência mensal (YYYY-MM). Sem parâmetro, usa o mês corrente no fuso
 * do tenant.
 */
final class MonthPeriodRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'month' => ['sometimes', 'date_format:Y-m'],
        ];
    }

    public function period(): MonthPeriod
    {
        $tenant = app(TenantContext::class)->tenant();
        $month = $this->validated('month');

        return $month === null
            ? MonthPeriod::containing($tenant->today())
            : MonthPeriod::fromString($month);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['month' => 'mês'];
    }
}
