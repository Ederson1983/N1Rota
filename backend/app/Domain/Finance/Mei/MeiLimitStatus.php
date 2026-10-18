<?php

namespace App\Domain\Finance\Mei;

use App\Domain\Finance\Decimal;

/**
 * Situação do faturamento do ano em relação ao limite anual INFORMADO pelo
 * motorista. As faixas comparam valores em reais exatos (bcmath), nunca o
 * percentual arredondado da tela:
 *
 *   sem limite       → not_configured
 *   < 75%            → normal
 *   ≥ 75% e < 90%    → attention
 *   ≥ 90% e < 100%   → critical
 *   = 100%           → reached
 *   > 100%           → exceeded
 *
 * Os limiares são escolhas de acompanhamento do produto, não regras fiscais.
 */
final class MeiLimitStatus
{
    public const NOT_CONFIGURED = 'not_configured';

    public const NORMAL = 'normal';

    public const ATTENTION = 'attention';

    public const CRITICAL = 'critical';

    public const REACHED = 'reached';

    public const EXCEEDED = 'exceeded';

    private const ATTENTION_PERCENT = '75';

    private const CRITICAL_PERCENT = '90';

    /**
     * @return array{status: string, used_percent: string|null, remaining: string|null, excess: string|null}
     */
    public static function evaluate(string $revenue, ?string $limit): array
    {
        if ($limit === null || Decimal::isZero($limit)) {
            return ['status' => self::NOT_CONFIGURED, 'used_percent' => null, 'remaining' => null, 'excess' => null];
        }

        // revenue × 100 comparado a limite × limiar: sem divisão nem arredondamento.
        $revenueTimes100 = Decimal::mul($revenue, '100');
        $status = match (true) {
            Decimal::compare($revenue, $limit) > 0 => self::EXCEEDED,
            Decimal::compare($revenue, $limit) === 0 => self::REACHED,
            Decimal::compare($revenueTimes100, Decimal::mul($limit, self::CRITICAL_PERCENT)) >= 0 => self::CRITICAL,
            Decimal::compare($revenueTimes100, Decimal::mul($limit, self::ATTENTION_PERCENT)) >= 0 => self::ATTENTION,
            default => self::NORMAL,
        };

        $difference = Decimal::sub($limit, $revenue);

        return [
            'status' => $status,
            // Só para exibição (2 casas, truncado para nunca mostrar 100% antes de atingir).
            'used_percent' => bcmul(Decimal::div($revenue, $limit), '100', 2),
            'remaining' => Decimal::compare($difference, '0') >= 0 ? Decimal::round($difference) : '0.00',
            'excess' => Decimal::compare($difference, '0') < 0 ? Decimal::round(Decimal::sub($revenue, $limit)) : null,
        ];
    }

    /** Faixas que merecem aviso fora do módulo (Dashboard). */
    public static function isNoteworthy(string $status): bool
    {
        return in_array($status, [self::ATTENTION, self::CRITICAL, self::REACHED, self::EXCEEDED], true);
    }
}
