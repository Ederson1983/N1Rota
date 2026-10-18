<?php

namespace App\Domain\Billing\Gateway;

/**
 * Dados do pagador repassados ao provedor na contratação. O N1Rota não os
 * grava: o documento (CPF/CNPJ) é exigido pelo Asaas para criar o cliente e
 * vai direto para o provedor. Cartão nunca passa por aqui (página do provedor).
 */
final readonly class BillingCustomer
{
    public function __construct(
        public string $name,
        public string $email,
        public ?string $document = null,
    ) {}
}
