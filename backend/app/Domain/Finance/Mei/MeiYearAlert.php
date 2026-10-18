<?php

namespace App\Domain\Finance\Mei;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\MeiAnnualLimit;
use App\Domain\Finance\Models\MeiRecord;

/**
 * Aviso resumido do limite do MEI para o Dashboard: ano corrente da conta,
 * só quando a situação merece atenção (≥ 75% do limite informado). Não
 * bloqueia nada e não afirma irregularidade: é acompanhamento.
 */
final class MeiYearAlert
{
    /** @return array{year: int, status: string, used_percent: string|null, excess: string|null}|null */
    public function forYear(int $year): ?array
    {
        $limit = MeiAnnualLimit::forYear($year);
        if ($limit === null) {
            return null;
        }

        $revenue = Decimal::add('0', ...MeiRecord::query()
            ->whereBetween('competence', ["{$year}-01-01", "{$year}-12-01"])
            ->pluck('gross_revenue')
            ->all());
        $evaluation = MeiLimitStatus::evaluate($revenue, $limit->annual_limit);

        if (! MeiLimitStatus::isNoteworthy($evaluation['status'])) {
            return null;
        }

        return [
            'year' => $year,
            'status' => $evaluation['status'],
            'used_percent' => $evaluation['used_percent'],
            'excess' => $evaluation['excess'],
        ];
    }
}
