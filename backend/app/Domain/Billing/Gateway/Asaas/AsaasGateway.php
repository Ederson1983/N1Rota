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
use App\Domain\Tenancy\Scopes\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Asaas: sandbox em desenvolvimento e testes; conta real só em produção
 * (AsaasClient confere endereço e tipo da chave). Duas modalidades, ambas como assinatura mensal no Asaas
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
 * Proteções contra duplicidade: o cliente do Asaas é reaproveitado pelo tenant
 * (externalReference); uma assinatura criada no Asaas cuja resposta se perdeu
 * (timeout) é reaproveitada na nova tentativa; POST nunca é repetido.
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
        // Cobrança removida (ex.: renovação excluída no cancelamento) ou restaurada.
        'PAYMENT_DELETED' => ProviderEventType::PaymentCanceled,
        'PAYMENT_RESTORED' => ProviderEventType::PaymentPending,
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
        $production = $environment === 'production';
        if (! in_array($environment, ['local', 'testing', 'production'], true) || $client->isProduction() !== $production) {
            throw new LogicException('Asaas: sandbox só em desenvolvimento e testes; conta real só em produção.');
        }
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** Sandbox: nenhum dinheiro real se move; os registros ficam marcados como teste. */
    public function isSimulated(): bool
    {
        return ! $this->client->isProduction();
    }

    public function openSubscription(Subscription $subscription, Plan $plan, ?BillingCustomer $customer = null): OpenedSubscription
    {
        $method = $subscription->payment_method ?? throw new InvalidArgumentException('Forma de pagamento não informada.');
        if ($customer === null || $customer->document === null || $customer->document === '') {
            throw new AsaasException('O Asaas exige o CPF ou CNPJ do pagador para criar a cobrança.');
        }

        $billingType = self::billingType($method);
        $customerId = $this->customerFor($subscription->tenant_id, $customer);
        $created = $this->reusableSubscription($customerId, $subscription, $billingType) ?? $this->client->post('/subscriptions', [
            'customer' => $customerId,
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
        return new OpenedSubscription($reference, $this->openInvoiceUrl($reference));
    }

    public function pendingCheckoutUrl(Subscription $subscription): ?string
    {
        return $this->openInvoiceUrl($this->reference($subscription));
    }

    /**
     * Troca a forma de pagamento: a assinatura e as cobranças ainda em aberto passam
     * para a nova forma (updatePendingPayments), sem criar cobrança nova; pagamentos
     * já feitos não mudam. Para cartão, o titular informa o cartão na fatura da
     * próxima cobrança (as seguintes são automáticas).
     */
    public function changePaymentMethod(Subscription $subscription, PaymentMethod $method): ?string
    {
        $reference = $this->reference($subscription);
        $billingType = self::billingType($method);
        $updated = $this->client->put("/subscriptions/{$reference}", ['billingType' => $billingType, 'updatePendingPayments' => true]);

        // Mesma proteção da contratação (ex.: Pix sem chave Pix ativa na conta): volta como estava.
        if (($updated['billingType'] ?? null) !== $billingType) {
            if ($subscription->payment_method !== null) {
                $this->client->put("/subscriptions/{$reference}", ['billingType' => self::billingType($subscription->payment_method), 'updatePendingPayments' => true]);
            }
            throw new AsaasException("O Asaas registrou {$updated['billingType']} em vez de {$billingType}; troca desfeita. Verifique a chave Pix da conta.");
        }

        return $method === PaymentMethod::CreditCard ? $this->openInvoiceUrl($reference) : null;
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
     * Não renovar ($endsAt = fim da vigência paga): nenhuma cobrança pode vencer
     * a partir dessa data. O Asaas gera a cobrança \40 dias antes do vencimento e
     * o endDate NÃO remove cobranças já geradas (visto no sandbox): por isso o
     * endDate fica no dia anterior e as cobranças em aberto desse vencimento em
     * diante são excluídas. Pagamentos feitos não são tocados.
     *
     * Encerrar já ($endsAt nulo): remove a assinatura (o Asaas apaga as cobranças
     * pendentes e mantém as pagas). Já removida = nada a fazer.
     */
    public function requestCancellation(Subscription $subscription, ?CarbonImmutable $endsAt): void
    {
        $reference = $this->reference($subscription);

        if ($endsAt === null) {
            try {
                $this->client->delete("/subscriptions/{$reference}");
            } catch (AsaasException $exception) {
                if ($exception->getCode() !== 404) {
                    throw $exception;
                }
            }

            return;
        }

        $lastDue = $endsAt->setTimezone(self::TIMEZONE)->startOfDay();
        $this->client->put("/subscriptions/{$reference}", ['endDate' => $lastDue->subDay()->toDateString()]);

        foreach ($this->openPayments($reference) as $payment) {
            if (CarbonImmutable::parse((string) $payment['dueDate'], self::TIMEZONE)->greaterThanOrEqualTo($lastDue)) {
                $this->client->delete('/payments/'.rawurlencode((string) $payment['id']));
            }
        }
    }

    /**
     * Desfaz o pedido: sem data de término e com o próximo vencimento no fim da
     * vigência paga, para o Asaas voltar a gerar a cobrança removida (confirmado
     * no sandbox: nextDueDate volta a essa data).
     */
    public function revokeCancellation(Subscription $subscription): void
    {
        $body = ['endDate' => null];
        if ($subscription->current_period_end?->isFuture()) {
            $body['nextDueDate'] = $subscription->current_period_end->setTimezone(self::TIMEZONE)->toDateString();
        }

        $this->client->put('/subscriptions/'.$this->reference($subscription), $body);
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
        $failureReason = $name === 'PAYMENT_DELETED' ? 'Cobrança excluída (não será cobrada)' : (self::FAILURE_REASONS[$name] ?? null);

        return new WebhookEvent(
            externalEventId: $payload['id'],
            type: $type,
            subscriptionReference: $subscriptionRef,
            occurredAt: $occurredAt,
            payload: $payload,
            paymentReference: $payment['id'],
            amount: isset($payment['value']) ? number_format((float) $payment['value'], 2, '.', '') : null,
            currency: 'BRL',
            failureReason: $failureReason,
            // Vigência paga: do vencimento da cobrança até um ciclo depois (plano mensal).
            periodStart: $succeeded && $dueDate !== null ? $dueDate : null,
            periodEnd: $succeeded && $dueDate !== null ? $dueDate->addMonthNoOverflow() : null,
            dueDate: $dueDate,
        );
    }

    /** Recupera timeout/race usando exclusivamente referência devolvida pela API autenticada. */
    public function recoverCommercialSubscription(string $reference): ?string
    {
        try {
            $remote = $this->client->get('/subscriptions/'.rawurlencode($reference));
        } catch (AsaasException $exception) {
            if ($exception->getCode() === 404) {
                return null;
            }
            throw $exception;
        }
        $local = $remote['externalReference'] ?? null;
        if (! is_string($local) || ! Str::isUuid($local)) {
            return null;
        }

        return DB::scalar('select billing.bind_commercial_subscription(?, ?)', [$local, $reference])
            ?? DB::scalar('select billing.tenant_for_provider_subscription(?, ?)', [self::NAME, $reference]);
    }

    /**
     * Cliente do Asaas por tenant (externalReference): reaproveita, nunca duplica.
     * CPF/CNPJ informado diferente do cadastrado (ex.: correção de digitação) é
     * atualizado no próprio cliente. O documento não é gravado no N1Rota.
     */
    private function customerFor(string $tenantId, BillingCustomer $customer): string
    {
        $document = (string) preg_replace('/\D/', '', (string) $customer->document);
        $found = $this->client->get('/customers', ['externalReference' => $tenantId, 'limit' => 1])['data'] ?? [];
        if (is_array($found[0] ?? null) && is_string($found[0]['id'] ?? null)) {
            if (($found[0]['cpfCnpj'] ?? null) !== $document) {
                $this->client->put('/customers/'.rawurlencode($found[0]['id']), ['cpfCnpj' => $document]);
            }

            return $found[0]['id'];
        }

        $created = $this->client->post('/customers', [
            'name' => $customer->name,
            'email' => $customer->email,
            'cpfCnpj' => $document,
            'externalReference' => $tenantId,
            // Avisos ao titular saem do N1Rota (decisão comercial pendente sobre os do Asaas).
            'notificationDisabled' => true,
        ]);

        return (string) ($created['id'] ?? throw new AsaasException('Resposta do Asaas sem id do cliente.'));
    }

    /**
     * Assinatura já existente no Asaas para esta contratação: a da própria
     * assinatura local (nova tentativa) ou uma órfã, criada numa tentativa cuja
     * resposta se perdeu (timeout) e que não pertence a nenhuma assinatura do
     * N1Rota. É reaproveitada (vinculada e com a forma pedida), nunca duplicada.
     *
     * @return array<string, mixed>|null
     */
    private function reusableSubscription(string $customerId, Subscription $subscription, string $billingType): ?array
    {
        $existing = $this->client->get('/subscriptions', ['customer' => $customerId, 'status' => 'ACTIVE', 'limit' => 10])['data'] ?? [];

        foreach ($existing as $candidate) {
            $external = is_array($candidate) ? ($candidate['externalReference'] ?? null) : null;
            $orphan = ! is_string($external) || ! Str::isUuid($external)
                || ! Subscription::withoutGlobalScope(TenantScope::class)->whereKey($external)->exists();

            if ($external !== $subscription->getKey() && ! $orphan) {
                continue;
            }

            $changes = array_filter([
                'externalReference' => $external === $subscription->getKey() ? null : $subscription->getKey(),
                'billingType' => ($candidate['billingType'] ?? null) === $billingType ? null : $billingType,
            ]);

            return $changes === []
                ? $candidate
                : $this->client->put('/subscriptions/'.rawurlencode((string) $candidate['id']), [...$changes, 'updatePendingPayments' => true]);
        }

        return null;
    }

    /**
     * Extrato das cobranças da assinatura para a conciliação (sem dados pessoais).
     *
     * @return list<array{id: string, status: string, due_date: CarbonImmutable, paid: bool, open: bool}>
     */
    public function paymentsSnapshot(string $subscriptionReference): array
    {
        $payments = $this->client->get('/subscriptions/'.rawurlencode($subscriptionReference).'/payments', ['limit' => 100])['data'] ?? [];

        return array_values(array_map(fn (array $payment): array => [
            'id' => (string) $payment['id'],
            'status' => (string) $payment['status'],
            'due_date' => CarbonImmutable::parse((string) $payment['dueDate'], self::TIMEZONE),
            'paid' => in_array($payment['status'], ['CONFIRMED', 'RECEIVED', 'RECEIVED_IN_CASH'], true),
            'open' => in_array($payment['status'], ['PENDING', 'OVERDUE'], true),
        ], array_filter($payments, fn ($payment): bool => is_array($payment) && isset($payment['id'], $payment['status'], $payment['dueDate']))));
    }

    /** @return list<array<string, mixed>> cobranças em aberto (pendentes ou vencidas) da assinatura */
    private function openPayments(string $reference): array
    {
        $payments = $this->client->get("/subscriptions/{$reference}/payments", ['limit' => 100])['data'] ?? [];

        return array_values(array_filter($payments, fn ($payment): bool => is_array($payment)
            && in_array($payment['status'] ?? null, ['PENDING', 'OVERDUE'], true)));
    }

    /** Fatura hospedada da cobrança em aberto mais antiga (onde se paga e se informa o cartão). */
    private function openInvoiceUrl(string $reference): ?string
    {
        $open = $this->openPayments($reference);
        usort($open, fn (array $a, array $b): int => strcmp((string) ($a['dueDate'] ?? ''), (string) ($b['dueDate'] ?? '')));
        $url = $open[0]['invoiceUrl'] ?? null;

        return is_string($url) ? $url : null;
    }

    private static function billingType(PaymentMethod $method): string
    {
        return $method === PaymentMethod::CreditCard ? 'CREDIT_CARD' : 'PIX';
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
