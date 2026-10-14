<?php

namespace App\Domain\Sales\Enums;

/**
 * Situação de uma intenção de contratação. "paid" e "activated" só são
 * alcançados por evento autenticado do provedor (webhook), nunca pelo
 * retorno do navegador.
 */
enum IntentStatus: string
{
    case Identified = 'identified';
    case CheckoutOpen = 'checkout_open';
    case PaymentPending = 'payment_pending';
    case PaymentDeclined = 'payment_declined';
    case Abandoned = 'abandoned';
    case Paid = 'paid';
    case Activated = 'activated';
    case Expired = 'expired';
    case RequiresReview = 'requires_review';

    /** Pode abrir (ou reabrir) o checkout. */
    public function canStartCheckout(): bool
    {
        return in_array($this, [self::Identified, self::CheckoutOpen, self::PaymentDeclined, self::Abandoned], true);
    }

    /** Pagamento já confirmado pelo provedor. */
    public function isPaid(): bool
    {
        return in_array($this, [self::Paid, self::Activated], true);
    }

    /** Estados em que a intenção ainda pode receber o primeiro pagamento. */
    public function awaitsPayment(): bool
    {
        return in_array($this, [self::Identified, self::CheckoutOpen, self::PaymentPending, self::PaymentDeclined, self::Abandoned], true);
    }
}
