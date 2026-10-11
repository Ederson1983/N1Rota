<?php

namespace App\Domain\Finance;

/**
 * Aritmética monetária exata sobre strings decimais (bcmath).
 * Nenhum valor financeiro passa por float.
 */
final class Money
{
    public const SCALE = 2;

    public static function add(string ...$values): string
    {
        $total = self::normalize('0');

        foreach ($values as $value) {
            $total = bcadd($total, $value, self::SCALE);
        }

        return $total;
    }

    /** Normaliza valores vindos do banco (ex.: "12.5", null) para "12.50". */
    public static function normalize(string|int|null $value, int $scale = self::SCALE): string
    {
        return bcadd((string) ($value ?? '0'), '0', $scale);
    }
}
