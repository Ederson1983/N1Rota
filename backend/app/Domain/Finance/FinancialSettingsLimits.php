<?php

namespace App\Domain\Finance;

/** Limites de validação dos parâmetros da Régua do Dia e das metas. */
final class FinancialSettingsLimits
{
    public const MAX_MONTHLY_AMOUNT = 1000000;

    public const MAX_PERCENT = 100;

    public const MIN_WORKDAYS = 1;

    public const MAX_WORKDAYS = 31;
}
