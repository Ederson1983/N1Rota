<?php

namespace App\Domain\Sales\Enums;

/** Situação de uma sessão de checkout aberta no provedor. */
enum CheckoutSessionStatus: string
{
    case Open = 'open';
    case Pending = 'pending';
    case Paid = 'paid';
    case Declined = 'declined';
    case Canceled = 'canceled';
    case Expired = 'expired';

    /** Ainda pode ser usada pelo comprador (reentrada no mesmo checkout). */
    public function isReusable(): bool
    {
        return $this === self::Open;
    }
}
