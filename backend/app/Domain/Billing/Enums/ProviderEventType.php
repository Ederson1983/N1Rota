<?php

namespace App\Domain\Billing\Enums;

/** Eventos normalizados que qualquer provedor de pagamento entrega ao N1Rota. */
enum ProviderEventType: string
{
    case PaymentSucceeded = 'payment_succeeded';
    case PaymentPending = 'payment_pending';
    case PaymentFailed = 'payment_failed';
    case PaymentRefunded = 'payment_refunded';
    // Cobrança excluída no provedor antes do pagamento (ex.: renovação removida no cancelamento).
    case PaymentCanceled = 'payment_canceled';
    // Checkout hospedado encerrado sem pagamento (desistência ou prazo).
    case CheckoutCanceled = 'checkout_canceled';
    case CheckoutExpired = 'checkout_expired';
    case SubscriptionSuspended = 'subscription_suspended';
    case SubscriptionCanceled = 'subscription_canceled';
    case SubscriptionExpired = 'subscription_expired';

    /** Estado resultante; null quando o evento só registra pagamento. */
    public function targetStatus(SubscriptionStatus $current): ?SubscriptionStatus
    {
        return match ($this) {
            self::PaymentSucceeded => SubscriptionStatus::Active,
            // Falha antes da primeira cobrança aprovada não muda o estado pendente.
            self::PaymentFailed => $current === SubscriptionStatus::Pending ? null : SubscriptionStatus::PastDue,
            self::PaymentRefunded, self::PaymentPending, self::PaymentCanceled, self::CheckoutCanceled, self::CheckoutExpired => null,
            self::SubscriptionSuspended => SubscriptionStatus::Suspended,
            self::SubscriptionCanceled => SubscriptionStatus::Canceled,
            self::SubscriptionExpired => SubscriptionStatus::Expired,
        };
    }

    public function paymentStatus(): ?PaymentStatus
    {
        return match ($this) {
            self::PaymentSucceeded => PaymentStatus::Succeeded,
            self::PaymentPending => PaymentStatus::Pending,
            self::PaymentFailed => PaymentStatus::Failed,
            self::PaymentRefunded => PaymentStatus::Refunded,
            self::PaymentCanceled => PaymentStatus::Canceled,
            default => null,
        };
    }
}
