<?php

namespace App\Domain\Billing\Enums;

/**
 * Estados comerciais da assinatura. As transições vêm do provedor de
 * pagamento (webhooks) ou da contratação; nenhum prazo de tolerância ou
 * cancelamento automático é aplicado pelo N1Rota.
 */
enum SubscriptionStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case PastDue = 'past_due';
    case Suspended = 'suspended';
    case Canceled = 'canceled';
    case Expired = 'expired';

    /** Estados que ainda ocupam a vaga de "assinatura em aberto" do tenant. */
    public function isOpen(): bool
    {
        return ! in_array($this, [self::Canceled, self::Expired], true);
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, match ($this) {
            self::Pending => [self::Active, self::Canceled, self::Expired],
            self::Active => [self::Active, self::PastDue, self::Suspended, self::Canceled, self::Expired],
            self::PastDue => [self::Active, self::Suspended, self::Canceled, self::Expired],
            self::Suspended => [self::Active, self::Canceled, self::Expired],
            self::Canceled, self::Expired => [],
        }, true);
    }
}
