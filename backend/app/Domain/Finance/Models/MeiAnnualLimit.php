<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Limite anual do MEI informado pelo motorista para um ano de referência.
 * O N1Rota não fixa valores legais. "legacy" = copiado do antigo valor único.
 *
 * @property string $id
 * @property int $year
 * @property string $annual_limit
 * @property string $source
 * @property string|null $updated_by
 */
class MeiAnnualLimit extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'finance.mei_annual_limits';

    protected $fillable = ['year', 'annual_limit', 'source', 'updated_by'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'annual_limit' => 'decimal:2',
        ];
    }

    public static function forYear(int $year): ?self
    {
        return self::query()->where('year', $year)->first();
    }
}
