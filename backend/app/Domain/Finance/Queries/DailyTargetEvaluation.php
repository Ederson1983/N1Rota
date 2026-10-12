<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\DailyTarget\DailyTargetResult;
use App\Domain\Finance\Models\FinancialSettings;

/** Resultado da Régua acompanhado dos parâmetros que o produziram. */
final readonly class DailyTargetEvaluation
{
    public function __construct(
        public FinancialSettings $settings,
        public DailyTargetResult $result,
        /** @var array<string, string> Origem de cada componente: structured | estimate */
        public array $sources = [],
    ) {}
}
