<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Models\Subscription;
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

    public function handle(CheckoutIntent $intent, PaymentGateway $gateway): CheckoutSession
    {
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
