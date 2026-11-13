<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\WebhookEvent;
use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\SubscriptionMailer;
use App\Domain\Billing\WebhookInbox;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;

/**
 * Aplica um evento autenticado do provedor à assinatura correspondente.
 *
 * O tenant é descoberto pela referência da assinatura no provedor (função
 * SECURITY DEFINER que devolve apenas o tenant_id); todo o resto roda sob o
 * RLS desse tenant. Não existe usuário nem vínculo nesta operação, por isso
 * o isolamento aqui é o do banco.
 */
final class ApplyProviderEvent
{
    public function __construct(
        private readonly TenantTransaction $tenantTransaction,
        private readonly FunnelRecorder $funnel,
        private readonly SubscriptionMailer $mailer,
    ) {}

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    public function handle(PaymentGateway $gateway, WebhookEvent $event, string $paymentEventId): array
    {
        $tenantId = DB::scalar(
            'select billing.tenant_for_provider_subscription(?, ?)',
            [$gateway->name(), $event->subscriptionReference],
        );

        if ($tenantId === null) {
            if ($gateway instanceof AsaasGateway && CheckoutIntent::query()
                ->where('provider', AsaasGateway::NAME)->whereNotNull('subscription_id')
                ->whereNull('provider_subscription_ref')->exists()) {
                $tenantId = $gateway->recoverCommercialSubscription($event->subscriptionReference);
            }
        }
        if ($tenantId === null) {
            return $this->outcome(WebhookInbox::IGNORED, 'Assinatura desconhecida para este provedor.');
        }

        return $this->tenantTransaction->run(
            (string) $tenantId,
            fn () => $this->applyWithinTenant($gateway, $event, $paymentEventId),
        );
    }

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    private function applyWithinTenant(PaymentGateway $gateway, WebhookEvent $event, string $paymentEventId): array
    {
        $subscription = Subscription::withoutGlobalScope(TenantScope::class)
            ->where('provider', $gateway->name())
            ->where('provider_subscription_ref', $event->subscriptionReference)
            ->lockForUpdate()
            ->firstOrFail();

        // Mesma cobrança confirmada de novo (ex.: Asaas envia CONFIRMED e, semanas depois,
        // RECEIVED do cartão): registra, mas não reativa, não renova e não avisa outra vez.
        $alreadySucceeded = $event->type === ProviderEventType::PaymentSucceeded
            && $this->paymentAlreadySucceeded($gateway, $event);

        $created = $this->recordPayment($gateway, $subscription, $event, $paymentEventId);

        if ($event->type === ProviderEventType::PaymentSucceeded && $event->paymentReference !== null
            && PaymentTransaction::withoutGlobalScope(TenantScope::class)->where('subscription_id', $subscription->id)
                ->where('provider_reference', $event->paymentReference)->where('status', 'refunded')->exists()) {
            return $this->outcome(WebhookInbox::IGNORED, 'Pagamento estornado não pode reativar a assinatura.', $subscription);
        }

        if ($alreadySucceeded) {
            return $this->outcome(WebhookInbox::IGNORED, 'Cobrança já confirmada antes; sem nova ativação.', $subscription);
        }

        if ($stale = $this->staleNote($subscription, $event)) {
            return $this->outcome(WebhookInbox::IGNORED, $stale, $subscription);
        }

        $target = $event->type->targetStatus($subscription->status);

        if ($target === null) {
            $this->touch($subscription, $event);
            if ($event->type === ProviderEventType::PaymentRefunded) {
                $this->mailer->send($subscription, SubscriptionUpdateNotification::REFUNDED);
            }
            // Pix mensal manual: cada nova cobrança de renovação é avisada ao titular.
            if ($created && $event->type === ProviderEventType::PaymentPending && $subscription->payment_method === PaymentMethod::Pix
                && in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)) {
                $this->mailer->send($subscription, SubscriptionUpdateNotification::PIX_CHARGE, $event->dueDate);
            }

            return $this->outcome(WebhookInbox::PROCESSED, null, $subscription);
        }

        if (! $subscription->status->canTransitionTo($target)) {
            return $this->outcome(
                WebhookInbox::IGNORED,
                "Transição {$subscription->status->value} → {$target->value} não permitida.",
                $subscription,
            );
        }

        if ($event->type === ProviderEventType::PaymentSucceeded) {
            $this->recordAcquisitionOrRenewal($gateway, $subscription, $event);
        }

        match ($event->type) {
            ProviderEventType::PaymentSucceeded => $this->applyPeriod($subscription, $event),
            ProviderEventType::SubscriptionCanceled => $subscription->canceled_at = $event->occurredAt,
            ProviderEventType::SubscriptionExpired => $subscription->ended_at = $event->occurredAt,
            default => null,
        };

        $this->markLatestEvent($subscription, $event);
        $previous = $subscription->status;
        $subscription->transitionTo($target, EventSource::Provider, $event->type->value, $paymentEventId);
        $this->notify($subscription, $previous, $event);

        return $this->outcome(WebhookInbox::PROCESSED, null, $subscription);
    }

    private function paymentAlreadySucceeded(PaymentGateway $gateway, WebhookEvent $event): bool
    {
        return $event->paymentReference !== null && PaymentTransaction::withoutGlobalScope(TenantScope::class)
            ->where('provider', $gateway->name())
            ->where('provider_reference', $event->paymentReference)
            ->where('status', 'succeeded')
            ->exists();
    }

    /**
     * Eventos fora de ordem (o provedor entrega "pelo menos uma vez", sem ordem garantida):
     * - pagamento aprovado com período informado vale pelo período, não pela hora do
     *   aviso: ativa/reativa se cobre além da vigência atual (ou se é o 1º); cobrança
     *   de período já coberto é registrada sem mudar o estado;
     * - atraso/recusa de uma cobrança que vence antes do fim da vigência já paga é
     *   antigo (aquele período foi pago depois) e não muda o estado;
     * - demais eventos de estado mais antigos que o último aplicado são ignorados.
     */
    private function staleNote(Subscription $subscription, WebhookEvent $event): ?string
    {
        if ($event->type === ProviderEventType::PaymentSucceeded && $event->periodEnd !== null) {
            return $subscription->status !== SubscriptionStatus::Pending
                && $subscription->current_period_end !== null
                && $event->periodEnd->lessThanOrEqualTo($subscription->current_period_end)
                    ? 'Pagamento de período já coberto; estado mantido.'
                    : null;
        }

        if ($event->type === ProviderEventType::PaymentFailed && $event->dueDate !== null) {
            return $subscription->current_period_end !== null && $event->dueDate->lessThan($subscription->current_period_end)
                ? 'Atraso de cobrança cujo período já está pago; estado mantido.'
                : null;
        }

        return $event->type->targetStatus($subscription->status) !== null
            && $subscription->last_provider_event_at !== null
            && $event->occurredAt->lessThan($subscription->last_provider_event_at)
                ? 'Evento anterior ao último aplicado; estado mantido.'
                : null;
    }

    /**
     * Uma transação por referência de pagamento do provedor; reentregas atualizam a mesma.
     * Um aviso atrasado nunca rebaixa a situação: pagamento aprovado não volta a pendente,
     * recusado ou cancelado; estorno é definitivo.
     *
     * @return bool true quando a transação foi criada agora
     */
    private function recordPayment(PaymentGateway $gateway, Subscription $subscription, WebhookEvent $event, string $paymentEventId): bool
    {
        $status = $event->type->paymentStatus();

        if ($status === null || $event->paymentReference === null) {
            return false;
        }

        $transaction = PaymentTransaction::withoutGlobalScope(TenantScope::class)
            ->where('provider', $gateway->name())
            ->where('provider_reference', $event->paymentReference)
            ->first();

        if ($transaction !== null && ! $this->canReplace($transaction->status, $status)) {
            return false;
        }

        $created = $transaction === null;
        if ($transaction === null) {
            if ($event->amount === null || $event->currency === null) {
                return false;
            }

            $transaction = new PaymentTransaction([
                'provider' => $gateway->name(),
                'is_simulated' => $gateway->isSimulated(),
                'provider_reference' => $event->paymentReference,
                'amount' => $event->amount,
                'currency' => $event->currency,
            ]);
            $transaction->tenant_id = $subscription->tenant_id;
            $transaction->subscription_id = $subscription->getKey();
        }

        $transaction->status = $status;
        $transaction->failure_reason = $event->failureReason;
        $transaction->occurred_at = $event->occurredAt;
        // Vencimento informado pelo provedor (projeção da cobrança na Nissitech Central).
        if ($event->dueDate !== null) {
            $transaction->due_date = $event->dueDate->toDateString();
        }
        $transaction->payment_event_id = $paymentEventId;
        $transaction->save();

        return $created;
    }

    private function canReplace(PaymentStatus $current, PaymentStatus $incoming): bool
    {
        return match ($current) {
            PaymentStatus::Refunded => false,
            PaymentStatus::Succeeded => $incoming === PaymentStatus::Refunded || $incoming === PaymentStatus::Succeeded,
            default => true,
        };
    }

    /**
     * Métricas comerciais: o primeiro pagamento aprovado de uma assinatura é
     * aquisição (Purchase, uma única vez por índice); os seguintes são
     * renovações, registradas separadamente e nunca enviadas como compra.
     */
    private function recordAcquisitionOrRenewal(PaymentGateway $gateway, Subscription $subscription, WebhookEvent $event): void
    {
        $succeeded = PaymentTransaction::withoutGlobalScope(TenantScope::class)
            ->where('subscription_id', $subscription->getKey())
            ->where('status', 'succeeded')
            ->count();

        $this->funnel->record(
            $succeeded <= 1 ? FunnelEvent::Purchase : FunnelEvent::SubscriptionRenewed,
            $succeeded <= 1 ? CheckoutIntent::query()->where('subscription_id', $subscription->id)->first() : null,
            subscriptionId: $subscription->getKey(),
            value: $event->amount,
            currency: $event->currency,
            isSimulated: $gateway->isSimulated(),
        );
    }

    /**
     * Vigência informada pelo provedor; sem período no evento, a anterior é mantida.
     * Um pagamento atrasado de ciclo anterior nunca encurta a vigência já paga.
     */
    private function applyPeriod(Subscription $subscription, WebhookEvent $event): void
    {
        if ($event->periodStart !== null && $event->periodEnd !== null && $event->periodEnd->greaterThan($event->periodStart)
            && ($subscription->current_period_end === null || $event->periodEnd->greaterThan($subscription->current_period_end))) {
            $subscription->startPeriod($event->periodStart, $event->periodEnd);
        }
    }

    /** Avisos ao titular: renovação, recusa e encerramento (a 1ª ativação tem e-mail próprio). */
    private function notify(Subscription $subscription, SubscriptionStatus $previous, WebhookEvent $event): void
    {
        $kind = match (true) {
            $event->type === ProviderEventType::PaymentSucceeded && $previous !== SubscriptionStatus::Pending => SubscriptionUpdateNotification::RENEWED,
            $event->type === ProviderEventType::PaymentFailed => SubscriptionUpdateNotification::PAYMENT_FAILED,
            in_array($subscription->status, [SubscriptionStatus::Canceled, SubscriptionStatus::Expired], true) => SubscriptionUpdateNotification::ENDED,
            default => null,
        };

        if ($kind !== null) {
            $date = $kind === SubscriptionUpdateNotification::RENEWED ? $subscription->current_period_end : $event->occurredAt;
            $this->mailer->send($subscription, $kind, $date);
        }
    }

    private function touch(Subscription $subscription, WebhookEvent $event): void
    {
        $this->markLatestEvent($subscription, $event);
        $subscription->save();
    }

    /** Guarda o evento mais recente já visto (nunca volta no tempo). */
    private function markLatestEvent(Subscription $subscription, WebhookEvent $event): void
    {
        if ($subscription->last_provider_event_at === null || $event->occurredAt->greaterThan($subscription->last_provider_event_at)) {
            $subscription->last_provider_event_at = $event->occurredAt;
        }
    }

    /** @return array{status: string, note: string|null, subscription_id: string|null} */
    private function outcome(string $status, ?string $note, ?Subscription $subscription = null): array
    {
        return ['status' => $status, 'note' => $note, 'subscription_id' => $subscription?->getKey()];
    }
}
