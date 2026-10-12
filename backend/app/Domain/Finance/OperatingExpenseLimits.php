<?php

namespace App\Domain\Finance;

/** Limites de sanidade de um custo operacional (barram erros de digitação). */
final class OperatingExpenseLimits
{
    public const MAX_AMOUNT = 100000;

    public const MAX_FUEL_LITERS = 500;

    public const MAX_DESCRIPTION_LENGTH = 255;

    public const PER_PAGE = 50;
}
