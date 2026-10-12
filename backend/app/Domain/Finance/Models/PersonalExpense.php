<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\ExpenseType;
use App\Domain\Finance\Enums\PersonalExpenseCategory;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Finance\Policies\PersonalExpensePolicy;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Despesa pessoal (M06). Recorrente: vale de start_month até end_month (ou
 * sem fim). Pontual: apenas em start_month.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile_id
 * @property PersonalExpenseCategory $category
 * @property string $subcategory
 * @property string|null $description
 * @property string $amount
 * @property ExpenseType $expense_type
 * @property bool $is_recurring
 * @property int $due_day
 * @property CarbonImmutable $start_month
 * @property CarbonImmutable|null $end_month
 */
#[UsePolicy(PersonalExpensePolicy::class)]
class PersonalExpense extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $table = 'finance.personal_expenses';

    protected $fillable = [
        'category',
        'subcategory',
        'description',
        'amount',
        'expense_type',
        'is_recurring',
        'due_day',
        'start_month',
        'end_month',
    ];

    protected function casts(): array
    {
        return [
            'category' => PersonalExpenseCategory::class,
            'expense_type' => ExpenseType::class,
            'amount' => 'decimal:2',
            'is_recurring' => 'boolean',
            'due_day' => 'integer',
            'start_month' => 'immutable_date',
            'end_month' => 'immutable_date',
        ];
    }

    /** @param  Builder<self>  $query */
    public function scopeApplicableTo(Builder $query, MonthPeriod $period): void
    {
        $month = $period->start->toDateString();

        $query->where('start_month', '<=', $month)
            ->where(fn (Builder $end) => $end->whereNull('end_month')->orWhere('end_month', '>=', $month));
    }

    /** Vencimento na competência; dia 31 vira o último dia em meses curtos. */
    public function dueDateIn(MonthPeriod $period): CarbonImmutable
    {
        return $period->start->setDay(min($this->due_day, $period->end->day));
    }

    /** @return HasMany<PersonalExpensePayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(PersonalExpensePayment::class, 'expense_id');
    }
}
