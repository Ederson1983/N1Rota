<?php

namespace App\Http\Requests\Vehicle;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;

/** Pagamento semanal do aluguel: semana de referência (até 7 dias), valor e dias trabalhados. */
final class SaveRentalPaymentRequest extends FormRequest
{
    private const DAYS_IN_WEEK = 7;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = app(TenantContext::class)->tenant()->today()->toDateString();

        return [
            'period_start' => ['required', 'date_format:Y-m-d'],
            'period_end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:period_start'],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'workdays' => ['required', 'integer', 'between:1,'.self::DAYS_IN_WEEK],
            'paid_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
        ];
    }

    /** @return array<string, mixed> */
    public function paymentAttributes(): array
    {
        $data = $this->validated();
        $start = CarbonImmutable::parse($data['period_start']);
        $end = isset($data['period_end'])
            ? CarbonImmutable::parse($data['period_end'])
            : $start->addDays(self::DAYS_IN_WEEK - 1);

        return [
            'period_start' => $start->toDateString(),
            'period_end' => $end->toDateString(),
            'amount' => (string) $data['amount'],
            'workdays' => (int) $data['workdays'],
            'paid_at' => $data['paid_at'],
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function ($validator): void {
            $start = $this->input('period_start');
            $end = $this->input('period_end');

            if (is_string($start) && is_string($end) && strtotime($end) - strtotime($start) > 6 * 86400) {
                $validator->errors()->add('period_end', 'A semana de referência tem no máximo 7 dias.');
            }
        }];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'period_start' => 'início da semana',
            'period_end' => 'fim da semana',
            'amount' => 'valor pago',
            'workdays' => 'dias trabalhados',
            'paid_at' => 'data do pagamento',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['paid_at.before_or_equal' => 'A data do pagamento não pode estar no futuro.'];
    }
}
