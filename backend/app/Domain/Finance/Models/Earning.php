<?php

namespace App\Domain\Finance\Models;

use App\Domain\Finance\Enums\AmountBasis;
use App\Domain\Finance\Enums\Platform;
use App\Domain\Finance\Enums\Shift;
use App\Domain\Finance\Policies\EarningPolicy;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Database\Factories\EarningFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Lançamento de ganho (M02). Valores monetários trafegam como string
 * decimal exata ("decimal:2"), nunca como float.
 *
 * A exclusão é lógica (soft delete) para preservar a rastreabilidade de
 * alterações com impacto financeiro (doc. mestre §9.1).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $profile_id
 * @property CarbonImmutable $work_date
 * @property Platform $platform
 * @property Shift $shift
 * @property string $amount
 * @property AmountBasis $amount_basis
 * @property string $tips
 * @property int $rides_count
 * @property string $distance_km
 * @property int $worked_minutes
 */
#[UseFactory(EarningFactory::class)]
#[UsePolicy(EarningPolicy::class)]
class Earning extends Model
{
    /** @use HasFactory<EarningFactory> */
    use BelongsToTenant, HasFactory, HasUuids, SoftDeletes;

    protected $table = 'finance.earnings';

    protected $fillable = [
        'work_date',
        'platform',
        'shift',
        'amount',
        'amount_basis',
        'tips',
        'rides_count',
        'distance_km',
        'worked_minutes',
    ];

    protected function casts(): array
    {
        return [
            'work_date' => 'immutable_date',
            'platform' => Platform::class,
            'shift' => Shift::class,
            'amount' => 'decimal:2',
            'amount_basis' => AmountBasis::class,
            'tips' => 'decimal:2',
            'rides_count' => 'integer',
            'distance_km' => 'decimal:3',
            'worked_minutes' => 'integer',
        ];
    }

    /** @return BelongsTo<DriverProfile, $this> */
    public function profile(): BelongsTo
    {
        return $this->belongsTo(DriverProfile::class, 'profile_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
