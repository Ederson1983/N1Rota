<?php

namespace App\Domain\Billing\Gateway\Asaas;

use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Exceptions\IgnorableWebhook;
use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Gateway\BillingCustomer;
use App\Domain\Billing\Gateway\OpenedCheckout;
use App\Domain\Billing\Gateway\OpenedSubscription;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\WebhookEvent;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Sales\Models\CheckoutIntent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

/**
 * Asaas (SANDBOX). Duas modalidades, ambas como assinatura mensal no Asaas
 * (POST /v3/subscriptions), que gera uma cobrança por ciclo:
 *
 * - Cartão recorrente (billingType CREDIT_CARD): o titular informa o cartão na
 *   fatura hospedada do Asaas (invoiceUrl); o N1Rota nunca recebe dados de cartão.
 * - Pix mensal manual (billingType PIX): cada cobrança mensal é paga pelo
 *   titular (QR Code / copia e cola). Gerar a cobrança NÃO é pagamento: só
 *   PAYMENT_RECEIVED confirma.
 *
 * Webhooks: autenticados pelo token configurado no painel do Asaas, enviado no
 * cabeçalho "asaas-access-token" (não é a chave da API). Entrega "pelo menos
 * uma vez": a idempotência fica na caixa de entrada (id "evt_..."), e eventos
 * antigos ou repetidos não reativam nada (ApplyProviderEvent).
 *
 * Restrito a desenvolvimento e testes nesta fase (sandbox; nunca produção).
 */
final class AsaasGateway implements PaymentGateway
{
    public const NAME = 'asaas';

    public const TOKEN_HEADER = 'asaas-access-token';

    /** Datas do Asaas são do horário de Brasília. */
    private const TIMEZONE = 'America/Sao_Paulo';

    /** Eventos de cobrança usados → evento normalizado. Os demais são ignorados (200). */
    private const PAYMENT_EVENTS = [
        'PAYMENT_CREATED' => ProviderEventType::PaymentPending,
        'PAYMENT_CONFIRMED' => ProviderEventType::PaymentSucceeded,
        'PAYMENT_RECEIVED' => ProviderEventType::PaymentSucceeded,
        'PAYMENT_OVERDUE' => ProviderEventType::PaymentFailed,
        'PAYMENT_CREDIT_CARD_CAPTURE_REFUSED' => ProviderEventType::PaymentFailed,
        'PAYMENT_REPROVED_BY_RISK_ANALYSIS' => ProviderEventType::PaymentFailed,
        'PAYMENT_REFUNDED' => ProviderEventType::PaymentRefunded,
    ];

    private const FAILURE_REASONS = [
        'PAYMENT_OVERDUE' => 'Cobrança vencida sem pagamento',
        'PAYMENT_CREDIT_CARD_CAPTURE_REFUSED' => 'Cartão recusado',
        'PAYMENT_REPROVED_BY_RISK_ANALYSIS' => 'Pagamento reprovado na análise de risco',
    ];

    /** Fim da assinatura no Asaas (removida ou inativada): nenhuma nova cobrança. */
    private const SUBSCRIPTION_END_EVENTS = ['SUBSCRIPTION_DELETED', 'SUBSCRIPTION_INACTIVATED'];

    public function __construct(
        private readonly AsaasClient $client,
        private readonly string $webhookToken,
        string $environment,
    ) {
        if (! in_array($environment, ['local', 'testing'], true)) {
            throw new LogicException('A integração Asaas (sandbox) só existe em desenvolvimento e testes nesta fase.');
        }
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** Sandbox: nenhum dinheiro real se move; os registros ficam marcados como teste. */
    public function isSimulated(): bool
    {
        return true;
    }

    public function openSubscription(Subscription $subscription, Plan $plan, ?BillingCustomer $customer = null): OpenedSubscription
    {
        $method = $subscription->payment_method ?? throw new InvalidArgumentException('Forma de pagamento não informada.');
        if ($customer === null || $customer->document === null || $customer->document === '') {
            throw new AsaasException('O Asaas exige o CPF ou CNPJ do pagador para criar a cobrança.');
        }

        $billingType = $method === PaymentMethod::CreditCard ? 'CREDIT_CARD' : 'PIX';
        $created = $this->client->post('/subscriptions', [
            'customer' => $this->customerFor($subscription->tenant_id, $customer),
            'billingType' => $billingType,
            'value' => (float) $plan->price_amount,
            'nextDueDate' => CarbonImmutable::now(self::TIMEZONE)->toDateString(),
            'cycle' => $plan->billing_interval === 'year' ? 'YEARLY' : 'MONTHLY',
            'description' => 'N1Rota · '.$plan->name,
            // Vínculo inequívoco com a assinatura do N1Rota (e, por ela, com o tenant).
            'externalReference' => $subscription->getKey(),
        ]);

        $reference = (string) ($created['id'] ?? throw new AsaasException('Resposta do Asaas sem id da assinatura.'));

        // O Asaas pode registrar outra forma (ex.: Pix vira BOLETO em conta sem chave Pix,
        // visto no sandbox). Nunca seguir com forma diferente da escolhida: desfaz e recusa.
        if (($created['billingType'] ?? null) !== $billingType) {
            $this->client->delete('/subscriptions/'.rawurlencode($reference));
            throw new AsaasException("O Asaas registrou {$created['billingType']} em vez de {$billingType}; assinatura desfeita. Verifique a chave Pix da conta.");
        }

        // Primeira cobrança já gerada: fatura hospedada (cartão é digitado lá, nunca aqui).
        $payments = $this->client->get("/subscriptions/{$reference}/payments")['data'] ?? [];
        $invoiceUrl = is_array($payments[0] ?? null) ? ($payments[0]['invoiceUrl'] ?? null) : null;

        return new OpenedSubscription($reference, is_string($invoiceUrl) ? $invoiceUrl : null);
    }

    /** O funil /contratar (checkout antes da conta) não usa o Asaas nesta fase. */
    public function openCheckout(CheckoutIntent $intent, Plan $plan, string $returnUrl): OpenedCheckout
    {
        throw new LogicException('Checkout de intenção não disponível no Asaas nesta fase.');
    }

    /**
     * Código Pix da cobrança (QR Code em base64, copia e cola e validade).
     * Gerar o código não significa pagamento.
     *
     * @return array{payload: string, encoded_image: string, expiration_date: string|null}
     */
    public function pixCode(string $paymentReference): array
    {
        $data = $this->client->get('/payments/'.rawurlencode($paymentReference).'/pixQrCode');

        return [
            'payload' => (string) ($data['payload'] ?? ''),
            'encoded_image' => (string) ($data['encodedImage'] ?? ''),
            'expiration_date' => isset($data['expirationDate']) ? (string) $data['expirationDate'] : null,
        ];
    }

    /**
     * Não renovar: encerra a assinatura no Asaas ao fim da vigência paga
     * (endDate), sem apagar cobranças já pagas. Sem vigência, nada a encerrar
     * no futuro: remove a assinatura (o Asaas apaga só as cobranças pendentes).
     */
    public function requestCancellation(Subscription $subscription): void
    {
        $reference = $this->reference($subscription);

        if ($subscription->current_period_end !== null) {
            $this->client->put("/subscriptions/{$reference}", [
                'endDate' => $subscription->current_period_end->setTimezone(self::TIMEZONE)->toDateString(),
            ]);

            return;
        }

        $this->client->delete("/subscriptions/{$reference}");
    }

    /** Desfaz o pedido: remove a data de término (validar no sandbox; ver documentação). */
    public function revokeCancellation(Subscription $subscription): void
    {
        $this->client->put('/subscriptions/'.$this->reference($subscription), ['endDate' => null]);
    }

    public function requestRefund(Subscription $subscription, string $paymentReference): void
    {
        $this->client->post('/payments/'.rawurlencode($paymentReference).'/refund');
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $token = (string) $request->header(self::TOKEN_HEADER);
        if ($this->webhookToken === '' || $token === '' || ! hash_equals($this->webhookToken, $token)) {
            throw new InvalidWebhookSignature('Token do webhook do Asaas ausente ou inválido.');
        }

        $payload = json_decode($request->getContent(), true);
        if (! is_array($payload) || ! is_string($payload['id'] ?? null) || ! is_string($payload['event'] ?? null)) {
            throw new InvalidArgumentException('Webhook do Asaas fora do formato esperado.');
        }

        $name = $payload['event'];
        $occurredAt = $this->date($payload['dateCreated'] ?? null) ?? CarbonImmutable::now();

        if (in_array($name, self::SUBSCRIPTION_END_EVENTS, true)) {
            $subscriptionRef = $payload['subscription']['id'] ?? null;
            if (! is_string($subscriptionRef)) {
                throw new InvalidArgumentException('Evento de assinatura sem id.');
            }

            return new WebhookEvent($payload['id'], ProviderEventType::SubscriptionCanceled, $subscriptionRef, $occurredAt, $payload);
        }

        $type = self::PAYMENT_EVENTS[$name] ?? throw new IgnorableWebhook("Evento {$name} não usado pelo N1Rota.");
        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];
        $subscriptionRef = $payment['subscription'] ?? null;
        if (! is_string($subscriptionRef) || ! is_string($payment['id'] ?? null)) {
            throw new IgnorableWebhook('Cobrança sem assinatura vinculada.');
        }

        $dueDate = $this->date($payment['dueDate'] ?? null);
        $succeeded = $type === ProviderEventType::PaymentSucceeded;

        return new WebhookEvent(
            externalEventId: $payload['id'],
            type: $type,
            subscriptionReference: $subscriptionRef,
            occurredAt: $occurredAt,
            payload: $payload,
            paymentReference: $payment['id'],
            amount: isset($payment['value']) ? number_format((float) $payment['value'], 2, '.', '') : null,
            currency: 'BRL',
            failureReason: self::FAILURE_REASONS[$name] ?? null,
            // Vigência paga: do vencimento da cobrança até um ciclo depois (plano mensal).
            periodStart: $succeeded && $dueDate !== null ? $dueDate : null,
            periodEnd: $succeeded && $dueDate !== null ? $dueDate->addMonthNoOverflow() : null,
        );
    }

    /** Cliente do Asaas por tenant (externalReference): reaproveita, nunca duplica. */
    private function customerFor(string $tenantId, BillingCustomer $customer): string
    {
        $found = $this->client->get('/customers', ['externalReference' => $tenantId, 'limit' => 1])['data'] ?? [];
        if (is_array($found[0] ?? null) && is_string($found[0]['id'] ?? null)) {
            return $found[0]['id'];
        }

        $created = $this->client->post('/customers', [
            'name' => $customer->name,
            'email' => $customer->email,
            'cpfCnpj' => preg_replace('/\D/', '', (string) $customer->document),
            'externalReference' => $tenantId,
            // Avisos ao titular saem do N1Rota (decisão comercial pendente sobre os do Asaas).
            'notificationDisabled' => true,
        ]);

        return (string) ($created['id'] ?? throw new AsaasException('Resposta do Asaas sem id do cliente.'));
    }

    private function reference(Subscription $subscription): string
    {
        return rawurlencode($subscription->provider_subscription_ref ?? throw new InvalidArgumentException('Assinatura sem referência no Asaas.'));
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        // Lida no horário de Brasília e gravada em UTC (o banco não pode receber a hora local sem fuso).
        return is_string($value) && $value !== '' ? CarbonImmutable::parse($value, self::TIMEZONE)->utc() : null;
    }
}
