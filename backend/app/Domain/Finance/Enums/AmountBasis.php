<?php

namespace App\Domain\Finance\Enums;

/**
 * Natureza do valor informado no ganho.
 *
 * O Rota Livre rotulava o campo como "Valor líquido" (já creditado pela
 * plataforma). Registrar a base evita reaplicar a taxa da plataforma sobre
 * valores líquidos (doc. mestre §10.2 e §10.4).
 */
enum AmountBasis: string
{
    case Net = 'net';
    case Gross = 'gross';
}
