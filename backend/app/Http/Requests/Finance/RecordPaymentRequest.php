<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Registro de pagamento (parcela de dívida ou despesa pessoal). Sem valor,
 * assume o valor previsto; a data não pode ser futura.
 */
final class RecordPaymentRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = app(TenantContext::class)->tenant()->today()->toDateString();

        return [
            'paid_at' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'amount' => ['sometimes', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'month' => ['sometimes', 'date_format:Y-m'],
        ];
    }

    public function paidAt(): string
    {
        return $this->validated('paid_at') ?? app(TenantContext::class)->tenant()->today()->toDateString();
    }

    public function amountOr(string $expected): string
    {
        return (string) ($this->validated('amount') ?? $expected);
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['paid_at' => 'data do pagamento', 'amount' => 'valor pago', 'month' => 'mês'];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['paid_at.before_or_equal' => 'A data do pagamento não pode estar no futuro.'];
    }
}
