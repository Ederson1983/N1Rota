<?php

namespace App\Domain\Finance\DailyTarget;

enum DailyTargetStatus: string
{
    /** Necessidade do mês já coberta pelo que foi recebido. */
    case GoalReached = 'goal_reached';

    /** Falta valor, mas não há dias planejados (ou de calendário) restantes. */
    case NoDaysLeft = 'no_days_left';

    /** Competência passada: sem meta diária, apenas o resultado do mês. */
    case MonthClosed = 'month_closed';

    /** Recebido hoje ≥ meta ajustada. */
    case MetToday = 'met_today';

    /** Recebido hoje ≥ 70% da meta ajustada (limiar do Rota Livre). */
    case OnTrack = 'on_track';

    case Behind = 'behind';
}
