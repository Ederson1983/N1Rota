<?php

namespace App\Domain\Vehicle\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use App\Domain\Vehicle\Enums\MaintenanceType;
use App\Domain\Vehicle\Policies\VehicleRecordPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Registro de manutenção (M09).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile_id
 * @property CarbonImmutable $service_date
 * @property MaintenanceType $service_type
 * @property string|null $description
 * @property string|null $odometer_km
 * @property string $cost
 * @property string|null $next_service_km
 * @property string|null $workshop
 */
#[UsePolicy(VehicleRecordPolicy::class)]
class MaintenanceRecord extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    protected $table = 'vehicle.maintenance_records';

    protected $fillable = ['service_date', 'service_type', 'description', 'odometer_km', 'cost', 'next_service_km', 'workshop'];

    protected function casts(): array
    {
        return [
            'service_date' => 'immutable_date',
            'service_type' => MaintenanceType::class,
            'odometer_km' => 'decimal:1',
            'cost' => 'decimal:2',
            'next_service_km' => 'decimal:1',
        ];
    }
}
