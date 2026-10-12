<?php

namespace App\Http\Requests\Vehicle;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Vehicle\Enums\MaintenanceType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Registro de manutenção (M09). */
final class SaveMaintenanceRequest extends FormRequest
{
    private const MAX_KM = 5000000;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $today = app(TenantContext::class)->tenant()->today()->toDateString();

        return [
            'service_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'service_type' => ['required', Rule::enum(MaintenanceType::class)],
            'description' => ['nullable', 'string', 'max:255'],
            'odometer_km' => ['nullable', 'decimal:0,1', 'min:0', 'max:'.self::MAX_KM],
            'cost' => ['required', 'decimal:0,2', 'gt:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT],
            'next_service_km' => ['nullable', 'decimal:0,1', 'min:0', 'max:'.self::MAX_KM, Rule::when($this->filled('odometer_km'), ['gt:odometer_km'])],
            'workshop' => ['nullable', 'string', 'max:120'],
        ];
    }

    /** @return array<string, mixed> */
    public function maintenanceAttributes(): array
    {
        $data = $this->validated();
        $text = fn (string $key): ?string => ($value = trim((string) ($data[$key] ?? ''))) === '' ? null : $value;

        return [
            'service_date' => $data['service_date'],
            'service_type' => $data['service_type'],
            'description' => $text('description'),
            'odometer_km' => isset($data['odometer_km']) ? (string) $data['odometer_km'] : null,
            'cost' => (string) $data['cost'],
            'next_service_km' => isset($data['next_service_km']) ? (string) $data['next_service_km'] : null,
            'workshop' => $text('workshop'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'service_date' => 'data',
            'service_type' => 'tipo',
            'description' => 'descrição',
            'odometer_km' => 'km atual',
            'cost' => 'custo',
            'next_service_km' => 'próxima revisão (km)',
            'workshop' => 'oficina',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'service_date.before_or_equal' => 'A data não pode estar no futuro.',
            'next_service_km.gt' => 'A próxima revisão deve ser maior que a quilometragem atual.',
        ];
    }
}
