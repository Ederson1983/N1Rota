<?php

namespace App\Domain\Finance;

use InvalidArgumentException;

/**
 * Aritmética decimal exata (bcmath) para regras financeiras.
 *
 * Cálculos intermediários usam INTERNAL_SCALE casas; o arredondamento para
 * exibição é explícito (round, meio para cima), conforme doc. mestre §10.4.
 */
final class Decimal
{
    public const INTERNAL_SCALE = 10;

    public static function add(string ...$values): string
    {
        $total = '0';

        foreach ($values as $value) {
            $total = bcadd($total, $value, self::INTERNAL_SCALE);
        }

        return $total;
    }

    public static function sub(string $minuend, string $subtrahend): string
    {
        return bcsub($minuend, $subtrahend, self::INTERNAL_SCALE);
    }

    public static function mul(string $left, string $right): string
    {
        return bcmul($left, $right, self::INTERNAL_SCALE);
    }

    public static function div(string $dividend, string $divisor): string
    {
        if (self::isZero($divisor)) {
            throw new InvalidArgumentException('Divisão por zero em cálculo financeiro.');
        }

        return bcdiv($dividend, $divisor, self::INTERNAL_SCALE);
    }

    /** Percentual (ex.: "22") como fração ("0.22"). */
    public static function percentage(string $percent): string
    {
        return self::div($percent, '100');
    }

    public static function maxZero(string $value): string
    {
        return self::compare($value, '0') < 0 ? '0' : $value;
    }

    public static function min(string $left, string $right): string
    {
        return self::compare($left, $right) <= 0 ? $left : $right;
    }

    public static function compare(string $left, string $right): int
    {
        return bccomp($left, $right, self::INTERNAL_SCALE);
    }

    public static function isZero(string $value): bool
    {
        return self::compare($value, '0') === 0;
    }

    /** Arredondamento meio para cima (afastando do zero) com N casas. */
    public static function round(string $value, int $scale = Money::SCALE): string
    {
        $offset = '0.'.str_repeat('0', $scale).'5';
        $adjusted = self::compare($value, '0') < 0
            ? bcsub($value, $offset, self::INTERNAL_SCALE)
            : bcadd($value, $offset, self::INTERNAL_SCALE);

        return bcadd($adjusted, '0', $scale);
    }
}
