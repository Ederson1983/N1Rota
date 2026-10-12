<?php

namespace App\Domain\Finance\Models;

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
 */
#[UseFactory(OperatingExpenseFactory::class)]
#[UsePolicy(OperatingExpensePolicy::class)]
class OperatingExpense extends Model
{
    /** @use HasFactory<OperatingExpenseFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'finance.operating_expenses';

    protected $fillable = ['expense_date', 'category', 'description', 'amount', 'fuel_liters'];

    protected function casts(): array
    {
        return [
            'expense_date' => 'immutable_date',
            'category' => OperatingExpenseCategory::class,
            'amount' => 'decimal:2',
            'fuel_liters' => 'decimal:3',
        ];
    }

    /** @return BelongsTo<DriverProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'profile_id');
    }
}
