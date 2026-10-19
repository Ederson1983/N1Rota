<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\WebhookEvent;
use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\ActivationTokens;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Notifications\SubscriptionConfirmedNotification;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Primeiro pagamento confirmado pelo provedor: associa ou cria a conta,
 * ativa a assinatura e prepara o primeiro acesso.
 *
 * - Intenção feita após login: a assinatura vai para a conta autenticada.
 * - Visitante: cria usuário (sem senha utilizável), tenant e vínculo de
 *   titular. Se nesse meio-tempo alguém se cadastrou com o mesmo e-mail, a
 *   assinatura vai para essa conta — o acesso continua exigindo o e-mail.
 * - Conta que já tem assinatura em aberto: nada é criado; a intenção fica
 *   para revisão (estorno) e o pagamento extra é registrado.
 *
 * Executado com a intenção bloqueada; o índice único da referência da
 * assinatura no provedor impede uma segunda assinatura para a mesma compra.
 */
final class ProvisionPaidAccount
{
    public function __construct(
        private readonly TenantTransaction $tenantTransaction,
        private readonly FunnelRecorder $funnel,
        private readonly ActivationTokens $activationTokens,
    ) {}

    public function handle(PaymentGateway $gateway, WebhookEvent $event, CheckoutIntent $intent, string $paymentEventId): ?string
    {
        [$user, $tenantId, $isNewAccount] = $this->resolveAccount($intent);

        if ($this->hasOpenSubscription($tenantId)) {
            $intent->status = IntentStatus::RequiresReview;
            $intent->review_reason = 'Conta já possui assinatura em aberto; pagamento a estornar.';
            $intent->user_id = $user->getKey();
            $intent->tenant_id = $tenantId;
            $intent->paid_at = $event->occurredAt;
            $intent->save();
            $this->funnel->record(FunnelEvent::DuplicatePayment, $intent, value: $event->amount, currency: $event->currency, isSimulated: $gateway->isSimulated());

            return null;
        }

        $subscription = $this->tenantTransaction->run($tenantId, fn () => $this->activateSubscription($gateway, $event, $intent, $tenantId, $paymentEventId));

        $intent->status = IntentStatus::Paid;
        $intent->subscription_id = $subscription->id;
        $intent->first_payment_ref = $event->paymentReference;
        $intent->paid_at = $event->occurredAt;
        $intent->user_id = $user->getKey();
        $intent->tenant_id = $tenantId;
        $intent->save();

        $this->funnel->record(
            FunnelEvent::Purchase,
            $intent,
            subscriptionId: $subscription->getKey(),
            value: $event->amount ?? $intent->plan->price_amount,
            currency: $event->currency ?? $intent->plan->currency,
            isSimulated: $gateway->isSimulated(),
        );

        if ($isNewAccount) {
            $this->activationTokens->issueAndSend($user, $intent);
        } else {
            DB::afterCommit(fn () => rescue(fn () => $user->notify(new SubscriptionConfirmedNotification($intent->plan->name))));
        }

        return $subscription->getKey();
    }

    /** @return array{0: User, 1: string, 2: bool} usuário, tenant e se a conta foi criada agora */
    private function resolveAccount(CheckoutIntent $intent): array
    {
        if ($intent->user_id !== null && $intent->tenant_id !== null) {
            return [$intent->user, $intent->tenant_id, $intent->user->isPendingCommercialActivation()];
        }

        $email = (string) $intent->lead?->email;
        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            $tenantId = $existing->memberships()->where('role', MembershipRole::Owner)->value('tenant_id');
            if ($tenantId !== null) {
                // Conta criada pelo funil e ainda não ativada continua precisando do link de ativação.
                return [$existing, $tenantId, $existing->email_verified_at === null && $this->createdByFunnel($existing)];
            }
        }

        $user = User::create([
            'name' => (string) $intent->lead?->name,
            'email' => $email,
            // Sem senha utilizável: o primeiro acesso é pelo link de ativação.
            'password' => Str::password(64),
        ]);
        $tenant = Tenant::create(['display_name' => $user->name]);
        TenantMembership::create([
            'tenant_id' => $tenant->getKey(),
            'user_id' => $user->getKey(),
            'role' => MembershipRole::Owner,
        ]);

        return [$user, $tenant->getKey(), true];
    }

    private function createdByFunnel(User $user): bool
    {
        return CheckoutIntent::query()->where('user_id', $user->getKey())->whereNotNull('paid_at')->exists();
    }

    private function hasOpenSubscription(string $tenantId): bool
    {
        return $this->tenantTransaction->run($tenantId, fn () => Subscription::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->whereNotIn('status', ['canceled', 'expired'])
            ->exists());
    }

    private function activateSubscription(PaymentGateway $gateway, WebhookEvent $event, CheckoutIntent $intent, string $tenantId, string $paymentEventId): Subscription
    {
        $subscription = new Subscription([
            'plan_id' => $intent->plan_id,
            'provider' => $gateway->name(),
            'is_simulated' => $gateway->isSimulated(),
            'provider_subscription_ref' => $intent->provider_subscription_ref ?? $event->subscriptionReference,
        ]);
        $subscription->tenant_id = $tenantId;
        $subscription->applyContract(Plan::query()->findOrFail($intent->plan_id));
        $subscription->save();
        $subscription->recordCreation(EventSource::Provider, 'Contratação pela página de vendas');

        if ($event->periodStart !== null && $event->periodEnd !== null && $event->periodEnd->greaterThan($event->periodStart)) {
            $subscription->startPeriod($event->periodStart, $event->periodEnd);
        }
        // Versão do Contrato de Assinatura aceita na contratação (se havia uma publicada).
        $subscription->attachContract(DB::selectOne(
            "select d.id, a.body_hash from legal.acceptances a join legal.documents d on d.id = a.document_id
              where a.intent_id = ? and d.type = 'subscription_contract' order by a.accepted_at desc limit 1",
            [$intent->getKey()],
        ));
        $subscription->last_provider_event_at = $event->occurredAt;
        $subscription->transitionTo(SubscriptionStatus::Active, EventSource::Provider, $event->type->value, $paymentEventId);

        if ($event->paymentReference !== null) {
            $transaction = new PaymentTransaction([
                'provider' => $gateway->name(),
                'is_simulated' => $gateway->isSimulated(),
                'provider_reference' => $event->paymentReference,
                'amount' => $event->amount ?? $intent->plan->price_amount,
                'currency' => $event->currency ?? $intent->plan->currency,
            ]);
            $transaction->tenant_id = $tenantId;
            $transaction->subscription_id = $subscription->getKey();
            $transaction->status = PaymentStatus::Succeeded;
            $transaction->occurred_at = $event->occurredAt;
            $transaction->payment_event_id = $paymentEventId;
            $transaction->save();
        }

        return $subscription;
    }
}
