<?php

namespace App\Domain\Billing\Gateway;

use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Contrato de um provedor de pagamento (real ou de simulação). */
interface PaymentGateway
{
    /** Identificador gravado nas assinaturas e nos eventos (ex.: "simulated"). */
    public function name(): string;

    /** Verdadeiro para provedores que nunca movimentam dinheiro. */
    public function isSimulated(): bool;

    /** Abre a assinatura no provedor: referência dele e, se houver, página de pagamento. */
    public function openSubscription(Subscription $subscription, Plan $plan): OpenedSubscription;

    /**
     * Autentica e normaliza um webhook.
     *
     * @throws InvalidWebhookSignature assinatura ausente ou inválida
     * @throws InvalidArgumentException payload autenticado, mas fora do formato
     */
    public function parseWebhook(Request $request): WebhookEvent;
}
