<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Gateway\Asaas\AsaasException;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\BillingCustomer;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Legal\ContractingDocuments;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Models\CheckoutSession;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Abre (ou reabre) o checkout de uma intenção.
 *
 * - Sessão ainda válida: devolve a mesma página de pagamento (reentrada
 *   segura, sem criar cobrança duplicada).
 * - Pagamento pendente no provedor: não abre outra cobrança.
 * - Recusa, desistência ou sessão vencida: abre uma nova sessão.
 * - Pago, expirado ou conta que já tem assinatura em aberto: recusa.
 */
final class OpenCheckout
{
    public function __construct(
        private readonly FunnelRecorder $funnel,
        private readonly TenantTransaction $tenantTransaction,
    ) {}

    public function handle(CheckoutIntent $intent, PaymentGateway $gateway, ?PaymentMethod $method = null, ?string $document = null): CheckoutSession
    {
        if ($gateway instanceof AsaasGateway) {
            return $this->openAsaas($intent, $gateway, $method, $document);
        }

        return DB::transaction(function () use ($intent, $gateway): CheckoutSession {
            /** @var CheckoutIntent $intent */
            $intent = CheckoutIntent::query()->with('plan')->lockForUpdate()->findOrFail($intent->getKey());
            $now = now()->toImmutable();

            if ($intent->status->isPaid()) {
                throw new ApiProblem(409, 'already_paid', 'Este pagamento já foi confirmado. Verifique seu e-mail para ativar a conta.');
            }

            if ($intent->isExpired($now)) {
                $this->expire($intent);

                throw new ApiProblem(410, 'intent_expired', 'Esta tentativa de contratação expirou. Comece novamente.');
            }

            if ($intent->status === IntentStatus::PaymentPending) {
                throw new ApiProblem(409, 'payment_pending', 'Seu pagamento está em processamento. Aguarde a confirmação antes de tentar de novo.');
            }

            if (! $intent->status->canStartCheckout()) {
                throw new ApiProblem(409, 'checkout_unavailable', 'Não é possível abrir o pagamento desta contratação.');
            }

            if ($intent->tenant_id !== null && $this->tenantHasOpenSubscription($intent->tenant_id)) {
                throw new ApiProblem(409, 'subscription_exists', 'Sua conta já tem uma assinatura em aberto. Veja os detalhes em Assinatura.');
            }

            $current = $intent->sessions()->where('provider', $gateway->name())->first();
            if ($current !== null && $current->isUsable($now)) {
                return $current;
            }

            $opened = $gateway->openCheckout($intent, $intent->plan, config('n1rota.frontend_url').'/contratar/'.$intent->public_id);

            $session = new CheckoutSession([
                'provider' => $gateway->name(),
                'provider_reference' => $opened->reference,
                'checkout_url' => $opened->checkoutUrl,
                'initiate_event_id' => (string) Str::uuid7(),
                'expires_at' => $opened->expiresAt,
            ]);
            $session->intent_id = $intent->getKey();
            $session->save();

            $intent->status = IntentStatus::CheckoutOpen;
            $intent->provider = $gateway->name();
            $intent->is_simulated = $gateway->isSimulated();
            $intent->provider_subscription_ref = $opened->subscriptionReference;
            $intent->save();

            $this->funnel->record(
                FunnelEvent::InitiateCheckout,
                $intent,
                value: $intent->plan->price_amount,
                currency: $intent->plan->currency,
                isSimulated: $gateway->isSimulated(),
                eventId: $session->initiate_event_id,
            );

            return $session;
        });
    }

    private function openAsaas(CheckoutIntent $intent, AsaasGateway $gateway, ?PaymentMethod $method, ?string $document): CheckoutSession
    {
        $documents = app(ContractingDocuments::class);
        $documents->ensureReadyFor($gateway);
        $user = $intent->user;
        if ($user === null || (! $user->isActive() && ! $user->isPendingCommercialActivation())) {
            throw new ApiProblem(409, 'registration_required', 'Conclua o cadastro ou recupere seu link de contratação.');
        }
        $membership = $user->memberships()->where('tenant_id', $intent->tenant_id)->where('role', 'owner')->where('status', 'active')->firstOrFail();
        // Esta transação termina ANTES do HTTP: timeout não perde a referência idempotente.
        $this->tenantTransaction->runAs($membership->tenant, $membership, fn () => DB::transaction(function () use ($intent, $gateway, $method, $documents): void {
            $locked = CheckoutIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if ($locked->status->isPaid() || $locked->status === IntentStatus::RequiresReview || $locked->isExpired(now()->toImmutable())) {
                throw new ApiProblem(409, 'checkout_unavailable', 'Consulte a situação desta contratação ou recupere o link pelo e-mail.');
            }
            if ($locked->plan->status->value !== 'active') {
                throw new ApiProblem(409, 'plan_unavailable', 'Este plano não está disponível para novas contratações.');
            }
            $subscription = app(StartSubscription::class)->prepare($locked->plan, $gateway, $documents->contract(), $method);
            if ($locked->subscription_id !== null && $locked->subscription_id !== $subscription->id) {
                throw new ApiProblem(409, 'subscription_exists', 'Já existe outra contratação para esta conta.');
            }
            $locked->forceFill(['subscription_id' => $subscription->id, 'provider' => $gateway->name()])->save();
        }));

        return $this->tenantTransaction->runAs($membership->tenant, $membership, fn () => DB::transaction(function () use ($intent, $gateway, $method, $document, $documents, $user): CheckoutSession {
            Subscription::query()->whereKey($intent->fresh()->subscription_id)->lockForUpdate()->firstOrFail();
            $locked = CheckoutIntent::query()->lockForUpdate()->findOrFail($intent->id);
            if ($locked->status->isPaid() || $locked->status === IntentStatus::RequiresReview) {
                throw new ApiProblem(409, 'already_paid', 'O pagamento já foi confirmado. Verifique o e-mail de ativação.');
            }
            [$subscription, $url] = app(StartSubscription::class)->handle($locked->plan, $gateway, $documents->contract(), $method,
                new BillingCustomer($user->name, $user->email, $document));
            if ($url === null) {
                throw new AsaasException('Pagamento em processamento; acompanhe a situação da contratação.');
            }
            $session = $locked->sessions()->first() ?? new CheckoutSession(['provider' => $gateway->name(), 'initiate_event_id' => (string) Str::uuid7()]);
            $session->intent_id = $locked->id;
            $session->provider_reference = $subscription->provider_subscription_ref;
            $session->checkout_url = $url;
            $session->expires_at = $locked->expires_at;
            $session->save();
            $locked->forceFill(['provider_subscription_ref' => $subscription->provider_subscription_ref, 'status' => IntentStatus::CheckoutOpen])->save();
            $this->funnel->record(FunnelEvent::InitiateCheckout, $locked, subscriptionId: $subscription->id,
                value: $subscription->price_amount, currency: $subscription->currency, isSimulated: $gateway->isSimulated(), eventId: $session->initiate_event_id);

            return $session;
        }));
    }

    private function expire(CheckoutIntent $intent): void
    {
        if ($intent->status !== IntentStatus::Expired) {
            $intent->status = IntentStatus::Expired;
            $intent->save();
        }
    }

    private function tenantHasOpenSubscription(string $tenantId): bool
    {
        return $this->tenantTransaction->run($tenantId, fn () => Subscription::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['canceled', 'expired'])
            ->exists());
    }
}
