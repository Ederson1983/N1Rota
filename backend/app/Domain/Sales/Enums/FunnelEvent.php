<?php

namespace App\Domain\Sales\Enums;

/**
 * Eventos internos do funil e o nome correspondente nas plataformas de
 * anúncio (quando existe). Eventos financeiros (Purchase) só são gerados
 * pelo servidor, a partir de confirmação do provedor de pagamento.
 */
enum FunnelEvent: string
{
    case LandingView = 'landing_view';
    case Lead = 'lead';
    case InitiateCheckout = 'initiate_checkout';
    case PaymentPending = 'payment_pending';
    case PaymentDeclined = 'payment_declined';
    case Purchase = 'purchase';
    case AccountActivated = 'account_activated';
    case SubscriptionRenewed = 'subscription_renewed';
    case DuplicatePayment = 'duplicate_payment';
    /** Cadastro gratuito no app (agregado por campanha; nunca enviado a plataformas). */
    case SignUp = 'sign_up';

    /** Nome padrão da Meta (Pixel/Conversions API); null quando não é enviado. */
    public function metaName(): ?string
    {
        return match ($this) {
            self::Lead => 'Lead',
            self::InitiateCheckout => 'InitiateCheckout',
            self::Purchase => 'Purchase',
            default => null,
        };
    }

    /** Conversões do Google Ads enviadas pelo servidor. */
    public function googleConversion(): ?string
    {
        return match ($this) {
            self::Purchase => 'purchase',
            default => null,
        };
    }
}
