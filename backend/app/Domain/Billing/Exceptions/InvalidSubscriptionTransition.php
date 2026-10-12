<?php

namespace App\Domain\Billing\Exceptions;

use App\Domain\Billing\Enums\SubscriptionStatus;
use RuntimeException;

final class InvalidSubscriptionTransition extends RuntimeException
{
    public static function between(SubscriptionStatus $from, SubscriptionStatus $to): self
    {
        return new self("Transição de assinatura inválida: {$from->value} → {$to->value}.");
    }
}
