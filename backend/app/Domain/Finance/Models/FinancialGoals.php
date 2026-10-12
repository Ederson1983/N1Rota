<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Concerns\EffectiveByMonth;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Metas de um perfil (M04), vigentes a partir de effective_from.
 * Atributo null = meta não definida.
 *
 * @property string $id
 * @property string $profile_id
 * @property CarbonImmutable $effective_from
 * @property string|null $monthly_received
 * @property string|null $monthly_gross_revenue
 * @property string|null $monthly_operating_result
 * @property string|null $monthly_distance_km
 * @property int|null $monthly_rides
 * @property int|null $monthly_worked_minutes
 * @property string|null $monthly_savings
 * @property string|null $weekly_received
 * @property string|null $daily_received
 */
class FinancialGoals extends Model
{
    use BelongsToTenant, EffectiveByMonth, HasUuids;

    public const TARGETS = [
        'monthly_received',
        'monthly_gross_revenue',
        'monthly_operating_result',
        'monthly_distance_km',
        'monthly_rides',
        'monthly_worked_minutes',
        'monthly_savings',
        'weekly_received',
        'daily_received',
    ];

    protected $table = 'finance.financial_goals';

    protected $fillable = self::TARGETS;

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'monthly_received' => 'decimal:2',
            'monthly_gross_revenue' => 'decimal:2',
            'monthly_operating_result' => 'decimal:2',
            'monthly_distance_km' => 'decimal:3',
            'monthly_rides' => 'integer',
            'monthly_worked_minutes' => 'integer',
            'monthly_savings' => 'decimal:2',
            'weekly_received' => 'decimal:2',
            'daily_received' => 'decimal:2',
        ];
    }
}
