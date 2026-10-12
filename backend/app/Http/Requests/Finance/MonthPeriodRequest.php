<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\MonthPeriod;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Competência mensal (YYYY-MM), nunca futura no fuso do tenant. Sem
 * parâmetro, usa o mês corrente.
 */
class MonthPeriodRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'month' => ['sometimes', 'date_format:Y-m'],
        ];
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $month = $this->input('month');

                if (is_string($month) && ! $validator->errors()->has('month') && $month > $this->currentMonth()) {
                    $validator->errors()->add('month', 'O mês não pode estar no futuro.');
                }
            },
        ];
    }

    public function period(): MonthPeriod
    {
        $month = $this->validated('month');

        return $month === null
            ? MonthPeriod::containing($this->tenantToday())
            : MonthPeriod::fromString($month);
    }

    protected function tenantToday(): CarbonImmutable
    {
        return app(TenantContext::class)->tenant()->today();
    }

    private function currentMonth(): string
    {
        return $this->tenantToday()->format('Y-m');
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['month' => 'mês'];
    }
}
