<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Finance\Money;
use Carbon\CarbonImmutable;

/** Custos operacionais lançados de um perfil em um intervalo (inclusivo). */
final readonly class OperatingExpenseTotals
{
    /**
     * @param  list<array{category: string, entries_count: int, amount_total: string}>  $byCategory
     */
    public function __construct(
        public string $amountTotal,
        public string $fuelLiters,
        public int $entriesCount,
        public array $byCategory,
    ) {}

    public static function forPeriod(DriverProfile $profile, CarbonImmutable $from, CarbonImmutable $to): self
    {
        $rows = OperatingExpense::query()
            ->whereBelongsTo($profile, 'profile')
            ->whereBetween('expense_date', [$from->toDateString(), $to->toDateString()])
            ->toBase()
            ->select('category')
            ->selectRaw('count(*) as entries_count')
            ->selectRaw('sum(amount) as amount_total')
            ->selectRaw('coalesce(sum(fuel_liters), 0) as fuel_liters')
            ->groupBy('category')
            ->orderBy('category')
            ->get();

        return new self(
            amountTotal: Money::add(...$rows->map(fn (object $row): string => (string) $row->amount_total)->all()),
            fuelLiters: Money::normalize(
                $rows->reduce(fn (string $carry, object $row): string => bcadd($carry, (string) $row->fuel_liters, 3), '0'),
                3,
            ),
            entriesCount: (int) $rows->sum('entries_count'),
            byCategory: $rows->map(fn (object $row): array => [
                'category' => $row->category,
                'entries_count' => (int) $row->entries_count,
                'amount_total' => Money::normalize($row->amount_total),
            ])->values()->all(),
        );
    }
}
