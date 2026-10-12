<?php

namespace App\Domain\Vehicle\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Veículo do perfil de carro próprio (M10). Um por perfil.
 *
 * @property string $id
 * @property string $profile_id
 * @property string $display_name
 * @property int|null $model_year
 * @property string $acquisition_value
 * @property string $residual_value
 * @property int $depreciation_km
 * @property string $current_odometer_km
 * @property string $monthly_km
 * @property string $ipva_monthly
 * @property string $insurance_monthly
 * @property string $financing_monthly
 * @property string $fuel_monthly
 */
class Vehicle extends Model
{
    use BelongsToTenant, HasUuids;

    /** Premissa do Rota Livre (§10.3), editável pelo motorista. */
    public const DEFAULT_DEPRECIATION_KM = 100000;

    protected $table = 'vehicle.vehicles';

    protected $fillable = [
        'display_name',
        'model_year',
        'acquisition_value',
        'residual_value',
        'depreciation_km',
        'current_odometer_km',
        'monthly_km',
        'ipva_monthly',
        'insurance_monthly',
        'financing_monthly',
        'fuel_monthly',
    ];

    protected function casts(): array
    {
        return [
            'model_year' => 'integer',
            'acquisition_value' => 'decimal:2',
            'residual_value' => 'decimal:2',
            'depreciation_km' => 'integer',
            'current_odometer_km' => 'decimal:1',
            'monthly_km' => 'decimal:1',
            'ipva_monthly' => 'decimal:2',
            'insurance_monthly' => 'decimal:2',
            'financing_monthly' => 'decimal:2',
            'fuel_monthly' => 'decimal:2',
        ];
    }
}
