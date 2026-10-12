<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Dívida (M07). Na criação, todos os campos; na edição (PUT), apenas
 * descrição e credor — valores e parcelas não mudam depois de gerados.
 */
final class SaveDebtRequest extends FormRequest
{
    private const MAX_INSTALLMENTS = 480;

    private const MAX_TOTAL = 10000000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $creating = $this->isMethod('post');
        $presence = $creating ? 'required' : 'prohibited';

        return [
            'description' => ['required', 'string', 'min:2', 'max:120'],
            'creditor' => ['nullable', 'string', 'max:120'],
            'total_amount' => [$presence, 'decimal:0,2', 'gt:0', 'max:'.self::MAX_TOTAL],
            'installment_amount' => [$presence, 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'installments_count' => [$presence, 'integer', 'between:1,'.self::MAX_INSTALLMENTS],
            'first_due_date' => [$presence, 'date_format:Y-m-d'],
            'tenant_id' => ['prohibited'],
            'profile_id' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public function debtAttributes(): array
    {
        $data = $this->validated();
        $creditor = trim((string) ($data['creditor'] ?? ''));

        $attributes = [
            'description' => trim($data['description']),
            'creditor' => $creditor === '' ? null : $creditor,
        ];

        if ($this->isMethod('post')) {
            $attributes += [
                'total_amount' => (string) $data['total_amount'],
                'installment_amount' => (string) $data['installment_amount'],
                'installments_count' => (int) $data['installments_count'],
                'first_due_date' => $data['first_due_date'],
            ];
        }

        return $attributes;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'description' => 'descrição',
            'creditor' => 'credor',
            'total_amount' => 'valor total',
            'installment_amount' => 'valor da parcela',
            'installments_count' => 'número de parcelas',
            'first_due_date' => 'primeiro vencimento',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['*.prohibited' => 'Valores e parcelas não podem ser alterados; exclua e cadastre novamente.'];
    }
}
