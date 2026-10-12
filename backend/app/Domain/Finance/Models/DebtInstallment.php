<?php

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Parcela de dívida com vencimento e pagamento próprios.
 *
 * @property string $id
 * @property string $profile_id
 * @property string $debt_id
 * @property int $installment_number
 * @property CarbonImmutable $due_date
 * @property string $amount
 * @property string|null $paid_amount
 * @property CarbonImmutable|null $paid_at
 */
class DebtInstallment extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'finance.debt_installments';

    protected $fillable = ['installment_number', 'due_date', 'amount', 'paid_amount', 'paid_at'];

    protected function casts(): array
    {
        return [
            'installment_number' => 'integer',
            'due_date' => 'immutable_date',
            'amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'paid_at' => 'immutable_date',
        ];
    }

    public function isPaid(): bool
    {
        return $this->paid_at !== null;
    }

    /** "paid", "overdue" (vencida em relação a hoje) ou "pending". */
    public function statusOn(CarbonImmutable $today): string
    {
        return match (true) {
            $this->isPaid() => 'paid',
            $this->due_date->lessThan($today) => 'overdue',
            default => 'pending',
        };
    }

    /** @return BelongsTo<Debt, $this> */
    public function debt(): BelongsTo
    {
        return $this->belongsTo(Debt::class, 'debt_id');
    }
}
