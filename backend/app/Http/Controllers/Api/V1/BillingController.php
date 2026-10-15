<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Actions\RequestCancellation;
use App\Domain\Billing\Actions\RevokeCancellation;
use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\SubscriptionAccess;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\TenantContext;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Assinatura do tenant: plano, estado comercial, vigência, histórico e
 * tentativas de pagamento. Transações do provedor de simulação vêm marcadas
 * como simuladas e nunca representam cobrança real.
 */
final class BillingController extends Controller
{
    public function show(GatewayRegistry $gateways): JsonResponse
    {
        $subscription = SubscriptionAccess::currentSubscription();
        $access = SubscriptionAccess::evaluate($subscription, now()->toImmutable());
        $gateway = $gateways->current();

        return response()->json(['data' => [
            'access' => [
                'level' => $access->level->value,
                'reason' => $access->reason,
                'enforced' => $access->enforced,
            ],
            'gateway' => $gateway === null
                ? ['available' => false, 'simulated' => false]
                : ['available' => true, 'simulated' => $gateway->isSimulated()],
            'subscription' => $subscription === null ? null : $this->subscriptionPayload($subscription),
            'plans' => Plan::query()->offered()->get()->map(fn (Plan $plan) => $this->planPayload($plan))->all(),
        ]]);
    }

    public function subscribe(Request $request, TenantContext $context, GatewayRegistry $gateways, StartSubscription $start): JsonResponse
    {
        if ($context->membership()->role !== MembershipRole::Owner) {
            throw new AccessDeniedHttpException;
        }

        $gateway = $gateways->current() ?? throw ApiProblem::billingUnavailable();

        $validated = $request->validate([
            'plan_code' => ['required', 'string', Rule::exists(Plan::class, 'code')->where('status', 'active')],
        ], attributes: ['plan_code' => 'plano']);

        $plan = Plan::query()->offered()->where('code', $validated['plan_code'])->sole();
        [$subscription, $checkoutUrl] = $start->handle($plan, $gateway);

        return response()->json(['data' => [
            ...$this->subscriptionPayload($subscription->load('plan')),
            'checkout_url' => $checkoutUrl,
        ]], 201);
    }

    /** Cancelamento pedido pelo titular da conta (confirmação explícita na tela). */
    public function cancel(Request $request, TenantContext $context, RequestCancellation $cancel): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        $request->validate(['confirm' => ['required', 'accepted']], attributes: ['confirm' => 'confirmação']);

        $outcome = $cancel->handle($subscription, EventSource::User);

        return response()->json(['data' => [
            ...$this->subscriptionPayload($subscription->refresh()->load('plan')),
            'outcome' => $outcome,
        ]]);
    }

    public function revokeCancellation(TenantContext $context, RevokeCancellation $revoke): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        $revoke->handle($subscription, EventSource::User);

        return response()->json(['data' => $this->subscriptionPayload($subscription->refresh()->load('plan'))]);
    }

    private function ownedOpenSubscription(TenantContext $context): Subscription
    {
        if ($context->membership()->role !== MembershipRole::Owner) {
            throw new AccessDeniedHttpException;
        }

        $subscription = SubscriptionAccess::currentSubscription();

        return $subscription !== null && $subscription->status->isOpen() ? $subscription : throw new NotFoundHttpException;
    }

    /** @return array<string, mixed> */
    private function subscriptionPayload(Subscription $subscription): array
    {
        return [
            'id' => $subscription->id,
            'status' => $subscription->status->value,
            'plan' => $this->planPayload($subscription->plan),
            'provider' => $subscription->provider,
            'is_simulated' => $subscription->is_simulated,
            'current_period_start' => $subscription->current_period_start?->toIso8601String(),
            'current_period_end' => $subscription->current_period_end?->toIso8601String(),
            'canceled_at' => $subscription->canceled_at?->toIso8601String(),
            'ended_at' => $subscription->ended_at?->toIso8601String(),
            // Condições contratadas (o catálogo pode mudar depois).
            'contract' => [
                'price_amount' => $subscription->price_amount ?? $subscription->plan->price_amount,
                'currency' => $subscription->currency ?? $subscription->plan->currency,
                'billing_interval' => $subscription->billing_interval ?? $subscription->plan->billing_interval->value,
                'contracted_at' => $subscription->created_at?->toIso8601String(),
            ],
            'cancellation' => [
                'requested_at' => $subscription->cancel_requested_at?->toIso8601String(),
                'effective_at' => $subscription->cancel_at?->toIso8601String(),
                'source' => $subscription->cancel_source,
            ],
            // Próxima cobrança: só com assinatura ativa, sem cancelamento pedido e com vigência conhecida.
            'next_charge_at' => $subscription->status === SubscriptionStatus::Active && $subscription->cancel_requested_at === null
                ? $subscription->current_period_end?->toIso8601String()
                : null,
            'actions' => [
                'can_cancel' => $subscription->status->isOpen() && ! $subscription->hasScheduledCancellation(),
                'can_revoke_cancellation' => $subscription->hasScheduledCancellation() && $subscription->cancel_at?->isFuture() === true,
                // Dependem de integração com provedor real (troca de plano e de forma de pagamento).
                'can_change_plan' => false,
                'can_update_payment_method' => false,
            ],
            'history' => $subscription->events()->get()->map(fn ($event) => [
                'from_status' => $event->from_status?->value,
                'to_status' => $event->to_status->value,
                'source' => $event->source->value,
                'reason' => in_array($event->reason, ['cancel_requested', 'cancel_revoked'], true) ? $event->reason : null,
                'occurred_at' => $event->occurred_at->toIso8601String(),
            ])->all(),
            'transactions' => $subscription->transactions()->limit(24)->get()->map(fn ($transaction) => [
                'id' => $transaction->id,
                'status' => $transaction->status->value,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'is_simulated' => $transaction->is_simulated,
                'failure_reason' => $transaction->failure_reason,
                'occurred_at' => $transaction->occurred_at->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function planPayload(Plan $plan): array
    {
        return [
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => $plan->description,
            'price_amount' => $plan->price_amount,
            'currency' => $plan->currency,
            'billing_interval' => $plan->billing_interval->value,
        ];
    }
}
