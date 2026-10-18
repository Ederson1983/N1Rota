<?php

namespace App\Domain\Billing\Enums;

/**
 * Forma de pagamento escolhida na contratação (modalidades previstas):
 * cartão recorrente (cobrança automática a cada mês) ou Pix mensal manual
 * (uma cobrança por mês, paga pelo titular; a renovação depende da confirmação).
 */
enum PaymentMethod: string
{
    case CreditCard = 'credit_card';
    case Pix = 'pix';
}
