<?php

namespace App\Domain\Vehicle\Models;

use App\Domain\Finance\Concerns\EffectiveByMonth;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Configuração do aluguel semanal (M08), versionada por competência.
 *
 * @property string $id
 * @property string $profile_id
 * @property CarbonImmutable $effective_from
 * @property string $weekly_amount
 * @property int $workdays_per_week
 * @property string $daily_fuel_estimate
 * @property string $other_monthly_costs
 */
class RentalSettings extends Model
{
    use BelongsToTenant, EffectiveByMonth, HasUuids;

    protected $table = 'vehicle.rental_settings';

    protected $fillable = ['weekly_amount', 'workdays_per_week', 'daily_fuel_estimate', 'other_monthly_costs'];

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'weekly_amount' => 'decimal:2',
            'workdays_per_week' => 'integer',
            'daily_fuel_estimate' => 'decimal:2',
            'other_monthly_costs' => 'decimal:2',
        ];
    }
}
