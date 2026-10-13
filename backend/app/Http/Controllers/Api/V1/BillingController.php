<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Actions\StartSubscription;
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
            'history' => $subscription->events()->get()->map(fn ($event) => [
                'from_status' => $event->from_status?->value,
                'to_status' => $event->to_status->value,
                'source' => $event->source->value,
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
