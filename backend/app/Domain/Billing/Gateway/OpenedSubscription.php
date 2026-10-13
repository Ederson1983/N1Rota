<?php

namespace App\Domain\Billing\Gateway;

/**
 * Resultado da abertura de uma assinatura no provedor: a referência dele e,
 * quando o provedor usa página de pagamento hospedada (como Asaas, Mercado
 * Pago e Efí), o endereço para onde o motorista deve ser levado.
 */
final readonly class OpenedSubscription
{
    public function __construct(
        public string $reference,
        public ?string $checkoutUrl = null,
    ) {}
}
