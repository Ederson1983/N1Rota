<?php

namespace App\Domain\Billing\Gateway;

use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Sales\Models\CheckoutIntent;
use Carbon\CarbonImmutable;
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
     * Cancelamento no provedor.
     * - $endsAt informado: não renovar; nenhuma cobrança com vencimento a partir
     *   dessa data (inclusive as já geradas) e o período pago é preservado;
     * - $endsAt nulo: encerrar já (sem período pago a preservar), removendo as
     *   cobranças pendentes; pagamentos já feitos continuam no provedor.
     */
    public function requestCancellation(Subscription $subscription, ?CarbonImmutable $endsAt): void;

    /**
     * Troca a forma de pagamento a partir da próxima cobrança em aberto, sem
     * gerar cobrança extra. Devolve a página de pagamento da próxima cobrança
     * quando o titular precisa agir nela (ex.: cadastrar o cartão).
     */
    public function changePaymentMethod(Subscription $subscription, PaymentMethod $method): ?string;

    /** Página de pagamento da cobrança em aberto (retomar uma contratação sem duplicar). */
    public function pendingCheckoutUrl(Subscription $subscription): ?string;

    /** Desfaz um pedido de cancelamento ainda não efetivado. */
    public function revokeCancellation(Subscription $subscription): void;

    /**
     * Pede ao provedor o estorno de um pagamento (ex.: direito de arrependimento).
     * O estorno só vale quando o provedor o confirma por webhook (payment_refunded).
     */
    public function requestRefund(Subscription $subscription, string $paymentReference): void;
}
