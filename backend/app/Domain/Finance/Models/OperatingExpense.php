<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Enums\InsurancePeriod;
use App\Domain\Finance\Enums\OperatingExpenseCategory;
use App\Domain\Finance\Policies\OperatingExpensePolicy;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Database\Factories\OperatingExpenseFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Custo operacional (M05). Exclusão lógica, como os ganhos.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile_id
 * @property CarbonImmutable $expense_date
 * @property OperatingExpenseCategory $category
 * @property string|null $description
 * @property string $amount
 * @property string|null $fuel_liters
 * @property InsurancePeriod|null $insurance_period
 * @property int|null $installment_number
 * @property int|null $installments_count
 */
#[UseFactory(OperatingExpenseFactory::class)]
#[UsePolicy(OperatingExpensePolicy::class)]
class OperatingExpense extends Model
{
    /** @use HasFactory<OperatingExpenseFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'finance.operating_expenses';

    protected $fillable = [
        'expense_date', 'category', 'description', 'amount', 'fuel_liters',
        'insurance_period', 'installment_number', 'installments_count',
    ];

    protected function casts(): array
    {
        return [
            'expense_date' => 'immutable_date',
            'category' => OperatingExpenseCategory::class,
            'amount' => 'decimal:2',
            'fuel_liters' => 'decimal:3',
            'insurance_period' => InsurancePeriod::class,
            'installment_number' => 'integer',
            'installments_count' => 'integer',
        ];
    }

    /**
     * Referência gerencial do seguro (nunca é somada como desembolso):
     *  - total do ciclo: valor pago × parcelas (anual parcelado) ou o próprio valor;
     *  - equivalente mensal: total do ciclo ÷ meses cobertos (12 no anual, 1 no mensal);
     *  - parcelas restantes: só no anual parcelado.
     * O desembolso real é sempre o "amount" deste registro, no mês da data.
     *
     * @return array{cycle_total: string, monthly_equivalent: string, remaining_installments: int|null}|null
     */
    public function insuranceReference(): ?array
    {
        if (! $this->category->isInsurance() || $this->insurance_period === null) {
            return null;
        }

        $cycleTotal = $this->installments_count === null
            ? (string) $this->amount
            : Decimal::mul((string) $this->amount, (string) $this->installments_count);

        return [
            'cycle_total' => Decimal::round($cycleTotal),
            'monthly_equivalent' => Decimal::round(Decimal::div($cycleTotal, (string) $this->insurance_period->months())),
            'remaining_installments' => $this->installments_count === null
                ? null
                : $this->installments_count - (int) $this->installment_number,
        ];
    }

    /** @return BelongsTo<DriverProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'profile_id');
    }
}
