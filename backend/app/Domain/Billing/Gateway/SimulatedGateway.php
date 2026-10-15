<?php

namespace App\Domain\Billing\Gateway;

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
    public function openSubscription(Subscription $subscription, Plan $plan): OpenedSubscription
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
    public function requestCancellation(Subscription $subscription): void {}

    public function revokeCancellation(Subscription $subscription): void {}

    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->webhookSecret);
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $body = $request->getContent();
        $signature = (string) $request->header(self::SIGNATURE_HEADER);

        if ($this->webhookSecret === '' || $signature === '' || ! hash_equals($this->sign($body), $signature)) {
            throw new InvalidWebhookSignature('Assinatura do webhook simulado inválida.');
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
