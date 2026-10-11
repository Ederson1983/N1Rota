<?php

namespace App\Domain\Finance\Enums;

/** Turnos do formulário de ganhos do Rota Livre. */
enum Shift: string
{
    case Morning = 'morning';
    case Afternoon = 'afternoon';
    case Night = 'night';
    case Dawn = 'dawn';
    case FullDay = 'full_day';
}
