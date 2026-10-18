<?php

namespace App\Domain\Finance\Enums;

/** Periodicidade do seguro do veículo: define o custo mensal equivalente (referência). */
enum InsurancePeriod: string
{
    case Monthly = 'monthly';
    case Annual = 'annual';

    /** Meses cobertos por um ciclo do seguro. */
    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Annual => 12,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Monthly => 'Mensal',
            self::Annual => 'Anual',
        };
    }
}
