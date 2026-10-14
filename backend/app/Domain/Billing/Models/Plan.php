<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\BillingInterval;
use App\Domain\Billing\Enums\PlanStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Plano comercial. Preços e intervalos são cadastrados pela operação
 * (n1rota:billing:plan); nenhum valor é definido no código.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property string $price_amount
 * @property string $currency
 * @property BillingInterval $billing_interval
 * @property PlanStatus $status
 */
class Plan extends Model
{
    use HasUuids;

    protected $table = 'billing.plans';

    protected $fillable = ['code', 'name', 'description', 'price_amount', 'currency', 'billing_interval', 'status', 'is_test'];

    protected function casts(): array
    {
        return [
            'price_amount' => 'decimal:2',
            'billing_interval' => BillingInterval::class,
            'status' => PlanStatus::class,
            'is_test' => 'boolean',
        ];
    }

    /** @param  Builder<Plan>  $query */
    public function scopeOffered(Builder $query): void
    {
        $query->where('status', PlanStatus::Active)
            // Plano de teste (fictício) nunca é oferecido fora de desenvolvimento e testes.
            ->when(! app()->environment(['local', 'testing']), fn (Builder $query) => $query->where('is_test', false))
            ->orderBy('price_amount');
    }
}
