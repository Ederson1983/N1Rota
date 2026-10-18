<?php

namespace App\Domain\Finance\Enums;

/** Categorias de custo operacional (Rota Livre + seguro do veículo). */
enum OperatingExpenseCategory: string
{
    case Fuel = 'fuel';
    case CarWash = 'car_wash';
    case Toll = 'toll';
    case Parking = 'parking';
    case Fine = 'fine';
    case VehicleInsurance = 'vehicle_insurance';
    case Other = 'other';

    /** Litros só fazem sentido para combustível. */
    public function acceptsLiters(): bool
    {
        return $this === self::Fuel;
    }

    /** Periodicidade e parcela só fazem sentido para o seguro do veículo. */
    public function isInsurance(): bool
    {
        return $this === self::VehicleInsurance;
    }

    public function label(): string
    {
        return match ($this) {
            self::Fuel => 'Combustível',
            self::CarWash => 'Lavagem',
            self::Toll => 'Pedágio',
            self::Parking => 'Estacionamento',
            self::Fine => 'Multa',
            self::VehicleInsurance => 'Seguro do Veículo',
            self::Other => 'Outros',
        };
    }
}
