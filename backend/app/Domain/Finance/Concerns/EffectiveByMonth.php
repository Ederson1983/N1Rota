<?php

namespace App\Domain\Finance\Concerns;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\MonthPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Registros versionados por competência: a linha vigente para um mês é a de
 * maior effective_from ≤ 1º dia do mês, dentro do mesmo perfil.
 *
 * @mixin Model
 */
trait EffectiveByMonth
{
    public static function effectiveFor(DriverProfile $profile, MonthPeriod $period): ?static
    {
        return static::query()
            ->where('profile_id', $profile->getKey())
            ->where('effective_from', '<=', $period->start->toDateString())
            ->orderByDesc('effective_from')
            ->first();
    }

    /** Busca ou prepara a linha da própria competência (para gravação). */
    public static function forMonth(DriverProfile $profile, MonthPeriod $period): static
    {
        return static::query()
            ->where('profile_id', $profile->getKey())
            ->where('effective_from', $period->start->toDateString())
            ->firstOr(function () use ($profile, $period) {
                $model = new static;
                $model->profile_id = $profile->getKey();
                $model->effective_from = $period->start;

                return $model;
            });
    }

    /** @param  Builder<static>  $query */
    public function scopeOfProfile(Builder $query, DriverProfile $profile): void
    {
        $query->where('profile_id', $profile->getKey());
    }
}
