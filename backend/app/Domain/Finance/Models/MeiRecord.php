<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Faturamento e DAS do MEI por competência (M11), no nível do tenant: o
 * limite anual vale por CNPJ, independentemente do perfil de veículo.
 *
 * @property string $id
 * @property CarbonImmutable $competence
 * @property string $gross_revenue
 * @property string $das_amount
 * @property CarbonImmutable|null $das_paid_at
 * @property string $platform_withholding
 */
class MeiRecord extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'finance.mei_records';

    protected $fillable = ['competence', 'gross_revenue', 'das_amount', 'das_paid_at', 'platform_withholding'];

    protected function casts(): array
    {
        return [
            'competence' => 'immutable_date',
            'gross_revenue' => 'decimal:2',
            'das_amount' => 'decimal:2',
            'das_paid_at' => 'immutable_date',
            'platform_withholding' => 'decimal:2',
        ];
    }
}
