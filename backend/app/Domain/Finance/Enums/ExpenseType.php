<?php

namespace App\Domain\Finance\Enums;

/** Despesa fixa (valor estável) ou variável (valor estimado que oscila). */
enum ExpenseType: string
{
    case Fixed = 'fixed';
    case Variable = 'variable';
}
