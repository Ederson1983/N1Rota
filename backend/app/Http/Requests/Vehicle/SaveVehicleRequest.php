<?php

namespace App\Http\Requests\Vehicle;

use App\Domain\Finance\FinancialSettingsLimits as Limits;
use Illuminate\Foundation\Http\FormRequest;

/** Dados do veículo próprio (M10). */
final class SaveVehicleRequest extends FormRequest
{
    private const MIN_YEAR = 1950;

    private const MAX_VALUE = 10000000;

    private const MAX_KM = 5000000;

    private const MONEY_FIELDS = ['ipva_monthly', 'insurance_monthly', 'financing_monthly', 'fuel_monthly'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $money = ['nullable', 'decimal:0,2', 'min:0', 'max:'.Limits::MAX_MONTHLY_AMOUNT];
        $km = ['nullable', 'decimal:0,1', 'min:0', 'max:'.self::MAX_KM];

        return [
            'display_name' => ['required', 'string', 'min:2', 'max:80'],
            'model_year' => ['nullable', 'integer', 'between:'.self::MIN_YEAR.','.((int) date('Y') + 1)],
            'acquisition_value' => ['required', 'decimal:0,2', 'gt:0', 'max:'.self::MAX_VALUE],
            'residual_value' => ['required', 'decimal:0,2', 'min:0', 'lte:acquisition_value'],
            'depreciation_km' => ['required', 'integer', 'min:1000', 'max:'.self::MAX_KM],
            'current_odometer_km' => $km,
            'monthly_km' => $km,
            ...array_fill_keys(self::MONEY_FIELDS, $money),
        ];
    }

    /** @return array<string, mixed> */
    public function vehicleAttributes(): array
    {
        $data = $this->validated();
        $attributes = [
            'display_name' => trim($data['display_name']),
            'model_year' => $data['model_year'] ?? null,
            'acquisition_value' => (string) $data['acquisition_value'],
            'residual_value' => (string) $data['residual_value'],
            'depreciation_km' => (int) $data['depreciation_km'],
            'current_odometer_km' => (string) ($data['current_odometer_km'] ?? '0'),
            'monthly_km' => (string) ($data['monthly_km'] ?? '0'),
        ];

        foreach (self::MONEY_FIELDS as $field) {
            $attributes[$field] = (string) ($data[$field] ?? '0');
        }

        return $attributes;
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'display_name' => 'modelo',
            'model_year' => 'ano',
            'acquisition_value' => 'valor de compra',
            'residual_value' => 'valor residual',
            'depreciation_km' => 'vida útil (km)',
            'current_odometer_km' => 'km atual',
            'monthly_km' => 'km por mês',
            'ipva_monthly' => 'IPVA por mês',
            'insurance_monthly' => 'seguro por mês',
            'financing_monthly' => 'financiamento por mês',
            'fuel_monthly' => 'combustível por mês',
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['residual_value.lte' => 'O valor residual não pode ser maior que o valor de compra.'];
    }
}
