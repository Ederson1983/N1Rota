<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\EarningLimits;
use App\Domain\Finance\Enums\AmountBasis;
use App\Domain\Finance\Enums\Platform;
use App\Domain\Finance\Enums\Shift;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validação de criação e substituição (PUT) de um ganho.
 * Valores monetários são aceitos como decimal com até 2 casas.
 * tenant_id e profile_id nunca são aceitos do cliente.
 */
final class SaveEarningRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = app(TenantContext::class)->tenant()->today()->toDateString();

        return [
            'work_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'platform' => ['required', Rule::enum(Platform::class)],
            'shift' => ['required', Rule::enum(Shift::class)],
            'amount' => ['required', 'decimal:0,2', 'gt:0', 'max:'.EarningLimits::MAX_AMOUNT],
            'amount_basis' => ['required', Rule::enum(AmountBasis::class)],
            'tips' => ['nullable', 'decimal:0,2', 'min:0', 'max:'.EarningLimits::MAX_TIPS],
            'rides_count' => ['nullable', 'integer', 'min:0', 'max:'.EarningLimits::MAX_RIDES],
            'distance_km' => ['nullable', 'decimal:0,3', 'min:0', 'max:'.EarningLimits::MAX_DISTANCE_KM],
            'worked_minutes' => ['nullable', 'integer', 'min:0', 'max:'.EarningLimits::MAX_WORKED_MINUTES],
            'tenant_id' => ['prohibited'],
            'profile_id' => ['prohibited'],
        ];
    }

    /** @return array<string, mixed> */
    public function earningAttributes(): array
    {
        $data = $this->validated();

        return [
            'work_date' => $data['work_date'],
            'platform' => $data['platform'],
            'shift' => $data['shift'],
            'amount' => (string) $data['amount'],
            'amount_basis' => $data['amount_basis'],
            'tips' => (string) ($data['tips'] ?? '0'),
            'rides_count' => (int) ($data['rides_count'] ?? 0),
            'distance_km' => (string) ($data['distance_km'] ?? '0'),
            'worked_minutes' => (int) ($data['worked_minutes'] ?? 0),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'work_date' => 'data',
            'platform' => 'plataforma',
            'shift' => 'turno',
            'amount' => 'valor',
            'amount_basis' => 'tipo de valor',
            'tips' => 'gorjetas',
            'rides_count' => 'corridas',
            'distance_km' => 'km rodados',
            'worked_minutes' => 'tempo trabalhado',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'work_date.before_or_equal' => 'A data não pode estar no futuro.',
            'amount.gt' => 'Informe um valor maior que zero.',
        ];
    }
}
