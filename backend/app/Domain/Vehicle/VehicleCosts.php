<?php

namespace App\Domain\Vehicle;

use App\Domain\Finance\Decimal;
use App\Domain\Vehicle\Models\RentalSettings;
use App\Domain\Vehicle\Models\Vehicle;

/**
 * Custos mensais estimados do veículo (fonte estruturada da Régua do Dia).
 *
 * Carro próprio (M10, fórmula do Rota Livre):
 *   depreciação = (compra − residual) / vida útil (km) × km/mês
 *   total       = depreciação + IPVA + seguro + financiamento + combustível
 *
 * Carro alugado (M08):
 *   custo/dia de trabalho = aluguel semanal / dias trabalhados na semana
 *   total = aluguel semanal × 4,33 + combustível/dia × dias/semana × 4,33 + outros
 *   (o Rota Livre multiplicava o combustível por 30 dias corridos — auditoria L10)
 */
final class VehicleCosts
{
    /** Semanas por mês usadas pelo Rota Livre para o aluguel semanal. */
    public const WEEKS_PER_MONTH = '4.33';

    /** Dias corridos usados pelo Rota Livre para o custo/dia do carro próprio. */
    public const DAYS_PER_MONTH = '30';

    /** @return array{depreciation: string, fixed: string, fuel: string, total: string, per_day: string, per_km: string|null} */
    public static function owner(Vehicle $vehicle): array
    {
        $depreciation = Decimal::mul(
            Decimal::div(Decimal::sub($vehicle->acquisition_value, $vehicle->residual_value), (string) $vehicle->depreciation_km),
            $vehicle->monthly_km,
        );
        $fixed = Decimal::add($vehicle->ipva_monthly, $vehicle->insurance_monthly, $vehicle->financing_monthly);
        $total = Decimal::add($depreciation, $fixed, $vehicle->fuel_monthly);

        return [
            'depreciation' => Decimal::round($depreciation),
            'fixed' => Decimal::round($fixed),
            'fuel' => Decimal::round($vehicle->fuel_monthly),
            'total' => Decimal::round($total),
            'per_day' => Decimal::round(Decimal::div($total, self::DAYS_PER_MONTH)),
            'per_km' => Decimal::isZero($vehicle->monthly_km) ? null : Decimal::round(Decimal::div($total, $vehicle->monthly_km)),
        ];
    }

    /** @return array{rent_monthly: string, fuel_monthly: string, other_monthly: string, total: string, cost_per_workday: string} */
    public static function rental(RentalSettings $settings): array
    {
        $rent = Decimal::mul($settings->weekly_amount, self::WEEKS_PER_MONTH);
        $workdaysPerMonth = Decimal::mul((string) $settings->workdays_per_week, self::WEEKS_PER_MONTH);
        $fuel = Decimal::mul($settings->daily_fuel_estimate, $workdaysPerMonth);

        return [
            'rent_monthly' => Decimal::round($rent),
            'fuel_monthly' => Decimal::round($fuel),
            'other_monthly' => Decimal::round($settings->other_monthly_costs),
            'total' => Decimal::round(Decimal::add($rent, $fuel, $settings->other_monthly_costs)),
            'cost_per_workday' => Decimal::round(Decimal::div($settings->weekly_amount, (string) $settings->workdays_per_week)),
        ];
    }
}
