<?php

namespace App\Domain\Billing\Gateway;

use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Sales\Models\CheckoutIntent;
use Illuminate\Http\Request;
use InvalidArgumentException;

/** Contrato de um provedor de pagamento (real ou de simulação). */
interface PaymentGateway
{
    /** Identificador gravado nas assinaturas e nos eventos (ex.: "simulated"). */
    public function name(): string;

    /** Verdadeiro para provedores que nunca movimentam dinheiro. */
    public function isSimulated(): bool;

    /**
     * Abre a assinatura no provedor: referência dele e, se houver, página de pagamento.
     * Provedores reais podem exigir dados do pagador (o Asaas exige CPF/CNPJ).
     */
    public function openSubscription(Subscription $subscription, Plan $plan, ?BillingCustomer $customer = null): OpenedSubscription;

    /**
     * Abre uma sessão de checkout hospedado para uma intenção de contratação.
     * Valor, moeda e período vêm do plano no servidor, nunca do navegador.
     * O provedor confirma o resultado por webhook com a referência do checkout.
     */
    public function openCheckout(CheckoutIntent $intent, Plan $plan, string $returnUrl): OpenedCheckout;

    /**
     * Autentica e normaliza um webhook.
     *
     * @throws InvalidWebhookSignature assinatura ausente ou inválida
     * @throws InvalidArgumentException payload autenticado, mas fora do formato
     */
    public function parseWebhook(Request $request): WebhookEvent;

    /**
     * Pede ao provedor que não renove a assinatura. O provedor confirma o
     * encerramento por webhook (subscription_canceled) ao fim da vigência.
     */
    public function requestCancellation(Subscription $subscription): void;

    /** Desfaz um pedido de cancelamento ainda não efetivado. */
    public function revokeCancellation(Subscription $subscription): void;

    /**
     * Pede ao provedor o estorno de um pagamento (ex.: direito de arrependimento).
     * O estorno só vale quando o provedor o confirma por webhook (payment_refunded).
     */
    public function requestRefund(Subscription $subscription, string $paymentReference): void;
}
