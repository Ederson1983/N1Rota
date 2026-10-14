<?php

namespace App\Domain\Billing\Gateway;

use Carbon\CarbonImmutable;

/**
 * Checkout aberto no provedor para uma intenção de contratação (antes de a
 * conta existir): referência da sessão, referência que a assinatura terá
 * nos eventos de renovação e a página de pagamento hospedada.
 */
final readonly class OpenedCheckout
{
    public function __construct(
        public string $reference,
        public string $subscriptionReference,
        public string $checkoutUrl,
        public CarbonImmutable $expiresAt,
    ) {}
}
