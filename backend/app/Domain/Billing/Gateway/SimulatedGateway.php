<?php

namespace App\Domain\Billing\Gateway;

use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Sales\Models\CheckoutIntent;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Provedor de SIMULAÇÃO para desenvolvimento e testes: não movimenta
 * dinheiro nem fala com nenhum serviço externo. Os webhooks são assinados
 * com HMAC-SHA256 (segredo local) exatamente como um provedor real faria,
 * para exercitar autenticação e idempotência. Recusa-se a existir fora dos
 * ambientes local e testing.
 */
final class SimulatedGateway implements PaymentGateway
{
    public const NAME = 'simulated';

    public const SIGNATURE_HEADER = 'X-N1Rota-Signature';

    public const TIMESTAMP_HEADER = 'X-N1Rota-Timestamp';

    /** Janela aceita entre o carimbo de tempo do evento e o relógio do servidor (anti-replay). */
    public const TOLERANCE_SECONDS = 300;

    public function __construct(private readonly string $webhookSecret, string $environment)
    {
        if (! in_array($environment, ['local', 'testing'], true)) {
            throw new LogicException('O provedor de pagamento simulado só existe em desenvolvimento e testes.');
        }
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function isSimulated(): bool
    {
        return true;
    }

    /** Sem página de pagamento: a confirmação vem do comando n1rota:billing:simulate. */
    public function openSubscription(Subscription $subscription, Plan $plan, ?BillingCustomer $customer = null): OpenedSubscription
    {
        return new OpenedSubscription('sim_sub_'.Str::lower((string) Str::ulid()));
    }

    /**
     * Checkout hospedado SIMULADO: uma página do próprio SPA, marcada como
     * simulação, onde quem testa escolhe o resultado (aprovar, pendente,
     * recusar, desistir). O resultado chega ao backend como webhook assinado,
     * pelo mesmo caminho de um provedor real.
     */
    public function openCheckout(CheckoutIntent $intent, Plan $plan, string $returnUrl): OpenedCheckout
    {
        $reference = 'sim_chk_'.Str::lower((string) Str::ulid());

        return new OpenedCheckout(
            reference: $reference,
            subscriptionReference: $intent->provider_subscription_ref ?? 'sim_sub_'.Str::lower((string) Str::ulid()),
            checkoutUrl: config('n1rota.frontend_url').'/pagamento-simulado/'.$reference,
            expiresAt: now()->toImmutable()->addMinutes((int) config('n1rota.sales.simulated_checkout_minutes')),
        );
    }

    /**
     * O provedor simulado só registra a intenção: o encerramento chega como
     * webhook simulado (n1rota:billing:maintain) ao fim da vigência.
     */
    public function requestCancellation(Subscription $subscription, ?CarbonImmutable $endsAt): void {}

    public function changePaymentMethod(Subscription $subscription, PaymentMethod $method): ?string
    {
        return null;
    }

    public function pendingCheckoutUrl(Subscription $subscription): ?string
    {
        return null;
    }

    public function revokeCancellation(Subscription $subscription): void {}

    /** Simulação: a confirmação chega como webhook simulado (SimulatedProviderEvents). */
    public function requestRefund(Subscription $subscription, string $paymentReference): void {}

    /**
     * Assinatura HMAC-SHA256 de "<timestamp>.<corpo>": alterar o corpo ou o
     * carimbo de tempo invalida a assinatura, e mensagens antigas são recusadas.
     */
    public function sign(string $body, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, $this->webhookSecret);
    }

    /** @return array<string, string> cabeçalhos HTTP (formato $_SERVER) de um webhook assinado agora */
    public function signedServerHeaders(string $body): array
    {
        $timestamp = now()->getTimestamp();

        return [
            'HTTP_'.str_replace('-', '_', strtoupper(self::SIGNATURE_HEADER)) => $this->sign($body, $timestamp),
            'HTTP_'.str_replace('-', '_', strtoupper(self::TIMESTAMP_HEADER)) => (string) $timestamp,
        ];
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $body = $request->getContent();
        $signature = (string) $request->header(self::SIGNATURE_HEADER);
        $timestamp = (string) $request->header(self::TIMESTAMP_HEADER);

        if ($this->webhookSecret === '' || $signature === '' || ! ctype_digit($timestamp)
            || abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS
            || ! hash_equals($this->sign($body, (int) $timestamp), $signature)) {
            throw new InvalidWebhookSignature('Assinatura do webhook simulado inválida ou expirada.');
        }

        $payload = json_decode($body, true);
        $type = is_array($payload) ? ProviderEventType::tryFrom((string) ($payload['type'] ?? '')) : null;

        if ($type === null || ! is_string($payload['id'] ?? null) || ! is_string($payload['subscription_ref'] ?? null)) {
            throw new InvalidArgumentException('Webhook simulado fora do formato esperado.');
        }

        $payment = is_array($payload['payment'] ?? null) ? $payload['payment'] : [];
        $period = is_array($payload['period'] ?? null) ? $payload['period'] : [];

        return new WebhookEvent(
            externalEventId: $payload['id'],
            type: $type,
            subscriptionReference: $payload['subscription_ref'],
            occurredAt: CarbonImmutable::parse((string) ($payload['occurred_at'] ?? 'now')),
            payload: $payload,
            paymentReference: isset($payment['reference']) ? (string) $payment['reference'] : null,
            amount: isset($payment['amount']) ? (string) $payment['amount'] : null,
            currency: isset($payment['currency']) ? (string) $payment['currency'] : null,
            failureReason: isset($payment['failure_reason']) ? (string) $payment['failure_reason'] : null,
            periodStart: isset($period['start']) ? CarbonImmutable::parse((string) $period['start']) : null,
            periodEnd: isset($period['end']) ? CarbonImmutable::parse((string) $period['end']) : null,
            checkoutReference: is_string($payload['checkout_ref'] ?? null) ? $payload['checkout_ref'] : null,
        );
    }
}
