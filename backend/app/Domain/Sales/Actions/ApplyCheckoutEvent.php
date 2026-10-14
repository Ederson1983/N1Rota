<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\WebhookEvent;
use App\Domain\Billing\WebhookInbox;
use App\Domain\Sales\Enums\CheckoutSessionStatus;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Models\CheckoutSession;

/**
 * Evento autenticado do provedor sobre um checkout de contratação.
 *
 * Roda dentro da transação do webhook, com sessão e intenção bloqueadas
 * (FOR UPDATE): webhooks repetidos ou simultâneos da mesma compra são
 * serializados e encontram o estado já aplicado. Eventos fora de ordem não
 * regridem: depois de pago, pendente/recusa/desistência são ignorados.
 */
final class ApplyCheckoutEvent
{
    public function __construct(
        private readonly ProvisionPaidAccount $provision,
        private readonly FunnelRecorder $funnel,
    ) {}

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    public function handle(PaymentGateway $gateway, WebhookEvent $event, string $paymentEventId): array
    {
        $session = CheckoutSession::query()
            ->where('provider', $gateway->name())
            ->where('provider_reference', $event->checkoutReference)
            ->lockForUpdate()
            ->first();

        if ($session === null) {
            return $this->outcome(WebhookInbox::IGNORED, 'Checkout desconhecido para este provedor.');
        }

        /** @var CheckoutIntent $intent */
        $intent = CheckoutIntent::query()->with(['plan', 'lead', 'user'])->lockForUpdate()->findOrFail($session->intent_id);

        return match ($event->type) {
            ProviderEventType::PaymentSucceeded => $this->succeeded($gateway, $event, $session, $intent, $paymentEventId),
            ProviderEventType::PaymentPending => $this->progress($session, $intent, CheckoutSessionStatus::Pending, IntentStatus::PaymentPending, FunnelEvent::PaymentPending),
            ProviderEventType::PaymentFailed => $this->progress($session, $intent, CheckoutSessionStatus::Declined, IntentStatus::PaymentDeclined, FunnelEvent::PaymentDeclined),
            ProviderEventType::CheckoutCanceled => $this->progress($session, $intent, CheckoutSessionStatus::Canceled, IntentStatus::Abandoned),
            ProviderEventType::CheckoutExpired => $this->progress($session, $intent, CheckoutSessionStatus::Expired, IntentStatus::Abandoned),
            default => $this->outcome(WebhookInbox::IGNORED, 'Evento não se aplica a checkout.'),
        };
    }

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    private function succeeded(PaymentGateway $gateway, WebhookEvent $event, CheckoutSession $session, CheckoutIntent $intent, string $paymentEventId): array
    {
        $session->status = CheckoutSessionStatus::Paid;
        $session->save();

        if ($intent->status->isPaid() || $intent->status === IntentStatus::RequiresReview) {
            // Segundo pagamento aprovado para a mesma contratação (outra sessão):
            // nada é provisionado de novo; fica registrado para estorno/revisão.
            $this->funnel->record(FunnelEvent::DuplicatePayment, $intent, value: $event->amount, currency: $event->currency, isSimulated: $gateway->isSimulated());

            return $this->outcome(WebhookInbox::IGNORED, 'Contratação já paga; pagamento adicional registrado para revisão.');
        }

        $subscriptionId = $this->provision->handle($gateway, $event, $intent, $paymentEventId);

        return $this->outcome(WebhookInbox::PROCESSED, $intent->status === IntentStatus::RequiresReview ? $intent->review_reason : null, $subscriptionId);
    }

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    private function progress(
        CheckoutSession $session,
        CheckoutIntent $intent,
        CheckoutSessionStatus $sessionStatus,
        IntentStatus $intentStatus,
        ?FunnelEvent $funnelEvent = null,
    ): array {
        if ($session->status === CheckoutSessionStatus::Paid || $intent->status->isPaid() || $intent->status === IntentStatus::RequiresReview) {
            return $this->outcome(WebhookInbox::IGNORED, 'Pagamento já confirmado; evento posterior ignorado.');
        }

        $session->status = $sessionStatus;
        $session->save();

        // Só a sessão mais recente define a situação da intenção.
        $latest = $intent->sessions()->first();
        if ($latest?->is($session) && $intent->status !== IntentStatus::Expired) {
            $intent->status = $intentStatus;
            $intent->save();
        }

        if ($funnelEvent !== null) {
            $this->funnel->record($funnelEvent, $intent, isSimulated: $intent->is_simulated);
        }

        return $this->outcome(WebhookInbox::PROCESSED, null);
    }

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    private function outcome(string $status, ?string $note, ?string $subscriptionId = null): array
    {
        return ['status' => $status, 'note' => $note, 'subscription_id' => $subscriptionId];
    }
}
