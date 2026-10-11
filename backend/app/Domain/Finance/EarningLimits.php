<?php

namespace App\Domain\Finance;

/**
 * Limites de sanidade de um lançamento de ganho. Não são regras financeiras:
 * apenas barram erros de digitação evidentes antes de atingir o banco.
 */
final class EarningLimits
{
    public const MAX_AMOUNT = 100000;

    public const MAX_TIPS = 100000;

    public const MAX_RIDES = 1000;

    public const MAX_DISTANCE_KM = 5000;

    /** Um lançamento não pode exceder um dia civil (24 h). */
    public const MAX_WORKED_MINUTES = 1440;

    public const PER_PAGE = 50;
}
