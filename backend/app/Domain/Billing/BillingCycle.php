<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Enums\BillingInterval;
use Carbon\CarbonImmutable;

/**
 * Política de datas da cobrança recorrente.
 *
 * - Dia-âncora: o dia do mês em que a assinatura começou (1 a 31).
 * - Cada período termina no mesmo dia-âncora do mês seguinte, no mesmo horário.
 * - Mês sem o dia-âncora (ex.: 31 em abril, 29–31 em fevereiro): o período
 *   termina no último dia daquele mês; no mês seguinte volta ao dia-âncora.
 *   Ex.: âncora 31 → 31/01, 28/02 (29/02 em ano bissexto), 31/03, 30/04, 31/05…
 * - Anual: mesmo dia e mês do ano seguinte (29/02 → 28/02 em ano comum).
 * - O vencimento da próxima cobrança é o fim do período em vigor.
 *
 * Com provedor real, as datas informadas por ele prevalecem; esta política
 * vale para o provedor simulado e para conferir divergências na conciliação.
 */
final class BillingCycle
{
    public static function anchorDay(CarbonImmutable $start): int
    {
        return $start->day;
    }

    public static function periodEnd(CarbonImmutable $start, int $anchorDay, BillingInterval|string $interval): CarbonImmutable
    {
        $interval = $interval instanceof BillingInterval ? $interval : BillingInterval::from($interval);
        $firstOfTarget = $interval === BillingInterval::Year
            ? $start->startOfMonth()->addYearNoOverflow()
            : $start->startOfMonth()->addMonthNoOverflow();

        return $firstOfTarget
            ->setDay(min($anchorDay, $firstOfTarget->daysInMonth))
            ->setTime($start->hour, $start->minute, $start->second);
    }
}
