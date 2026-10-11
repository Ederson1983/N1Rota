<?php

namespace App\Domain\Finance;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Competência mensal com datas civis inclusivas (primeiro e último dia).
 * Comparada com colunas DATE, portanto independente de fuso horário.
 */
final readonly class MonthPeriod
{
    private const FORMAT = 'Y-m';

    private function __construct(
        public CarbonImmutable $start,
        public CarbonImmutable $end,
    ) {}

    public static function containing(CarbonImmutable $date): self
    {
        $start = CarbonImmutable::create($date->year, $date->month, 1);

        return new self($start, $start->endOfMonth()->startOfDay());
    }

    public static function fromString(string $month): self
    {
        $date = CarbonImmutable::createFromFormat('!'.self::FORMAT, $month);

        if ($date === null || $date->format(self::FORMAT) !== $month) {
            throw new InvalidArgumentException("Competência inválida: [{$month}].");
        }

        return self::containing($date);
    }

    public function month(): string
    {
        return $this->start->format(self::FORMAT);
    }
}
