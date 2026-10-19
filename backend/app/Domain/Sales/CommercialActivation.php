<?php

namespace App\Domain\Sales;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\WebhookEvent;
use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;

/** Liga o motor financeiro existente à ativação; nunca cria outra assinatura. */
final class CommercialActivation
{
    public function __construct(private readonly TenantTransaction $tenants, private readonly ActivationTokens $tokens) {}

    public function apply(PaymentGateway $gateway, WebhookEvent $event, ?string $subscriptionId): void
    {
        if ($subscriptionId === null) {
            return;
        }
        $intent = CheckoutIntent::query()->where('subscription_id', $subscriptionId)->lockForUpdate()->first();
        if ($intent === null) {
            return;
        }
        $this->tenants->run($intent->tenant_id, function () use ($intent, $gateway, $event, $subscriptionId): void {
            $subscription = Subscription::withoutGlobalScope(TenantScope::class)->lockForUpdate()->findOrFail($subscriptionId);
            $user = User::query()->lockForUpdate()->findOrFail($intent->user_id);
            if (! $intent->status->isPaid() && $intent->status !== IntentStatus::RequiresReview
                && ($subscription->last_provider_event_at === null || ! $event->occurredAt->lessThan($subscription->last_provider_event_at))
                && in_array($event->type, [ProviderEventType::PaymentPending, ProviderEventType::PaymentFailed], true)) {
                $intent->status = $event->type === ProviderEventType::PaymentPending ? IntentStatus::PaymentPending : IntentStatus::PaymentDeclined;
                $intent->save();

                return;
            }
            if ($event->type === ProviderEventType::PaymentRefunded) {
                if ($intent->activated_at !== null && $intent->first_payment_ref !== $event->paymentReference) {
                    return; // Estorno de outra mensalidade segue as regras financeiras já existentes.
                }
                // Estorno não é mero cancelamento de renovação. Encerrar recorrência e acesso pago.
                if ($subscription->status->isOpen()) {
                    $gateway->requestCancellation($subscription, null);
                    $subscription->canceled_at = now();
                    $subscription->cancel_at = now();
                    $subscription->transitionTo(SubscriptionStatus::Canceled, EventSource::Provider, 'payment_refunded');
                }
                $intent->status = IntentStatus::RequiresReview;
                $intent->review_reason = 'Pagamento estornado; contratação encerrada, sem nova cobrança automática.';
                $intent->save();
                $this->invalidate($intent);

                return;
            }
            if (in_array($event->type, [ProviderEventType::SubscriptionCanceled, ProviderEventType::SubscriptionExpired], true)
                && in_array($subscription->status, [SubscriptionStatus::Canceled, SubscriptionStatus::Expired], true)
                && $intent->activated_at === null) {
                $intent->status = IntentStatus::RequiresReview;
                $intent->review_reason = 'Assinatura encerrada antes da ativação.';
                $intent->save();
                $this->invalidate($intent);

                return;
            }
            if ($event->type !== ProviderEventType::PaymentSucceeded || $intent->status->isPaid()
                || $intent->status === IntentStatus::RequiresReview || $subscription->status !== SubscriptionStatus::Active) {
                return;
            }
            $payment = PaymentTransaction::withoutGlobalScope(TenantScope::class)->where('subscription_id', $subscriptionId)
                ->where('provider_reference', $event->paymentReference)->where('status', 'succeeded')->first();
            if ($payment === null || $payment->amount !== $subscription->price_amount || $payment->currency !== $subscription->currency) {
                $intent->status = IntentStatus::RequiresReview;
                $intent->review_reason = 'Pagamento divergente do valor ou moeda contratados; verificar antes de ativar.';
                $intent->save();

                return;
            }
            $intent->status = IntentStatus::Paid;
            $intent->paid_at = $event->occurredAt;
            $intent->first_payment_ref = $event->paymentReference;
            $intent->provider_subscription_ref = $event->subscriptionReference;
            $intent->save();
            if ($user->isPendingCommercialActivation()) {
                $this->tokens->issueAndSend($user, $intent);
            }
        });
    }

    public function canActivate(CheckoutIntent $intent): bool
    {
        if ($intent->status !== IntentStatus::Paid || $intent->paid_at === null) {
            return false;
        }
        if ($intent->subscription_id === null) {
            // Compatibilidade com a jornada simulada anterior; só provisiona após pagamento.
            return $intent->is_simulated;
        }

        return $this->tenants->run($intent->tenant_id, fn () => Subscription::withoutGlobalScope(TenantScope::class)
            ->whereKey($intent->subscription_id)->whereIn('status', ['active', 'past_due', 'suspended'])->exists()
            && PaymentTransaction::withoutGlobalScope(TenantScope::class)->where('subscription_id', $intent->subscription_id)
                ->where('provider_reference', $intent->first_payment_ref)
                ->where('status', 'succeeded')->exists());
    }

    private function invalidate(CheckoutIntent $intent): void
    {
        DB::table('sales.activation_tokens')->where('intent_id', $intent->id)->whereNull('used_at')->update(['used_at' => now()]);
    }
}
