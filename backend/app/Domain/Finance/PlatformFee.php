<?php

namespace App\Domain\Finance;

/**
 * Conversão explícita entre faturamento bruto e recebimento líquido pela taxa
 * da plataforma informada pelo motorista (percentual, 0 ≤ taxa < 100).
 * Única fonte desta regra no sistema (doc. mestre §10.4: nunca aplicar a
 * taxa duas vezes).
 */
final class PlatformFee
{
    /** Bruto → líquido: bruto × (1 − taxa). */
    public static function netOf(string $gross, string $ratePercent): string
    {
        return Decimal::mul($gross, self::netFactor($ratePercent));
    }

    /** Líquido → bruto equivalente: líquido / (1 − taxa). */
    public static function grossOf(string $net, string $ratePercent): string
    {
        return Decimal::div($net, self::netFactor($ratePercent));
    }

    private static function netFactor(string $ratePercent): string
    {
        return Decimal::sub('1', Decimal::percentage($ratePercent));
    }
}
