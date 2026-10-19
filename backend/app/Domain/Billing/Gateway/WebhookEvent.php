<?php

namespace App\Domain\Billing\Gateway;

use App\Domain\Billing\Enums\ProviderEventType;
use Carbon\CarbonImmutable;

/**
 * Evento de provedor já autenticado e normalizado. Valores monetários e
 * períodos vêm sempre do provedor: o N1Rota não os calcula.
 */
final readonly class WebhookEvent
{
    /** @param  array<string, mixed>  $payload */
    public function __construct(
        public string $externalEventId,
        public ProviderEventType $type,
        public string $subscriptionReference,
        public CarbonImmutable $occurredAt,
        public array $payload,
        public ?string $paymentReference = null,
        public ?string $amount = null,
        public ?string $currency = null,
        public ?string $failureReason = null,
        public ?CarbonImmutable $periodStart = null,
        public ?CarbonImmutable $periodEnd = null,
        // Referência do checkout hospedado (primeiro pagamento de uma intenção de contratação).
        public ?string $checkoutReference = null,
        // Vencimento da cobrança: ordena eventos que chegam fora de ordem (ex.: atraso de
        // uma cobrança cujo período já foi pago).
        public ?CarbonImmutable $dueDate = null,
    ) {}
}
