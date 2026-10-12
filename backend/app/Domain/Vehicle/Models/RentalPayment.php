<?php

namespace App\Domain\Vehicle\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Vehicle\Policies\VehicleRecordPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Pagamento semanal do aluguel (M08): saída efetiva de caixa.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile_id
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property string $amount
 * @property int $workdays
 * @property CarbonImmutable $paid_at
 */
#[UsePolicy(VehicleRecordPolicy::class)]
class RentalPayment extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $table = 'vehicle.rental_payments';

    protected $fillable = ['period_start', 'period_end', 'amount', 'workdays', 'paid_at'];

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_date',
            'period_end' => 'immutable_date',
            'amount' => 'decimal:2',
            'workdays' => 'integer',
            'paid_at' => 'immutable_date',
        ];
    }
}
