<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Policies\DebtPolicy;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Dívida (M07) com parcelas geradas no cadastro.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile_id
 * @property string $description
 * @property string|null $creditor
 * @property string $total_amount
 * @property string $installment_amount
 * @property int $installments_count
 * @property CarbonImmutable $first_due_date
 */
#[UsePolicy(DebtPolicy::class)]
class Debt extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $table = 'finance.debts';

    protected $fillable = [
        'description',
        'creditor',
        'total_amount',
        'installment_amount',
        'installments_count',
        'first_due_date',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'installment_amount' => 'decimal:2',
            'installments_count' => 'integer',
            'first_due_date' => 'immutable_date',
        ];
    }

    /** @return HasMany<DebtInstallment, $this> */
    public function installments(): HasMany
    {
        return $this->hasMany(DebtInstallment::class, 'debt_id')->orderBy('installment_number');
    }
}
