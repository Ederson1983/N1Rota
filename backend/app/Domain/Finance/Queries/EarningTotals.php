<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Enums\AmountBasis;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Money;
use App\Domain\Finance\PlatformFee;
use Carbon\CarbonImmutable;

/**
 * Somatórios de ganhos de um perfil em um intervalo de datas (inclusivo),
 * separados por base para que nenhuma comparação misture bruto e líquido:
 *
 * - netReceived: valores declarados como líquidos + todas as gorjetas
 *   (gorjeta não sofre taxa da plataforma);
 * - grossAmount: valores declarados como brutos, ainda sem conversão.
 */
final readonly class EarningTotals
{
    public function __construct(
        public string $netReceived,
        public string $grossAmount,
        public string $tips,
        public int $rides,
        public string $distanceKm,
        public int $workedMinutes,
        public int $workedDays,
    ) {}

    /**
     * Recebido líquido equivalente. Sem taxa configurada (null), valores
     * brutos ficam fora da soma em vez de serem tratados como líquidos.
     */
    public function receivedNet(?string $platformRate): string
    {
        return $platformRate === null
            ? $this->netReceived
            : Decimal::add($this->netReceived, PlatformFee::netOf($this->grossAmount, $platformRate));
    }

    public static function forPeriod(DriverProfile $profile, CarbonImmutable $from, CarbonImmutable $to): self
    {
        $row = Earning::query()
            ->whereBelongsTo($profile, 'profile')
            ->whereBetween('work_date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->selectRaw(
                'coalesce(sum(amount) filter (where amount_basis = ?), 0) + coalesce(sum(tips), 0) as net_received',
                [AmountBasis::Net->value],
            )
            ->selectRaw(
                'coalesce(sum(amount) filter (where amount_basis = ?), 0) as gross_amount',
                [AmountBasis::Gross->value],
            )
            ->selectRaw('coalesce(sum(tips), 0) as tips')
            ->selectRaw('coalesce(sum(rides_count), 0) as rides')
            ->selectRaw('coalesce(sum(distance_km), 0) as distance_km')
            ->selectRaw('coalesce(sum(worked_minutes), 0) as worked_minutes')
            ->selectRaw('count(distinct work_date) as worked_days')
            ->first();

        return new self(
            netReceived: Money::normalize($row->net_received),
            grossAmount: Money::normalize($row->gross_amount),
            tips: Money::normalize($row->tips),
            rides: (int) $row->rides,
            distanceKm: Money::normalize($row->distance_km, 3),
            workedMinutes: (int) $row->worked_minutes,
            workedDays: (int) $row->worked_days,
        );
    }
}
