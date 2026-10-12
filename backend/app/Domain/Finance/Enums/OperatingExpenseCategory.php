<?php

namespace App\Domain\Finance\Enums;

/** Categorias de custo operacional do Rota Livre. */
enum OperatingExpenseCategory: string
{
    case Fuel = 'fuel';
    case CarWash = 'car_wash';
    case Toll = 'toll';
    case Parking = 'parking';
    case Fine = 'fine';
    case Other = 'other';

    /** Litros só fazem sentido para combustível. */
    public function acceptsLiters(): bool
    {
        return $this === self::Fuel;
    }
}
