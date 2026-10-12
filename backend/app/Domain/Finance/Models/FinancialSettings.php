<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Concerns\EffectiveByMonth;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Parâmetros da Régua do Dia de um perfil, vigentes a partir de effective_from.
 *
 * @property string $id
 * @property string $profile_id
 * @property CarbonImmutable $effective_from
 * @property string $desired_income
 * @property bool $include_personal_expenses
 * @property string $personal_expenses_monthly
 * @property string $debt_installments_monthly
 * @property string $operating_costs_monthly
 * @property string $taxes_monthly
 * @property string $reserve_percentage
 * @property string $platform_rate
 * @property int $planned_workdays
 */
class FinancialSettings extends Model
{
    use BelongsToTenant, EffectiveByMonth, HasUuids;

    protected $table = 'finance.financial_settings';

    protected $fillable = [
        'desired_income',
        'include_personal_expenses',
        'personal_expenses_monthly',
        'debt_installments_monthly',
        'operating_costs_monthly',
        'taxes_monthly',
        'reserve_percentage',
        'platform_rate',
        'planned_workdays',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'immutable_date',
            'desired_income' => 'decimal:2',
            'include_personal_expenses' => 'boolean',
            'personal_expenses_monthly' => 'decimal:2',
            'debt_installments_monthly' => 'decimal:2',
            'operating_costs_monthly' => 'decimal:2',
            'taxes_monthly' => 'decimal:2',
            'reserve_percentage' => 'decimal:2',
            'platform_rate' => 'decimal:2',
            'planned_workdays' => 'integer',
        ];
    }
}
