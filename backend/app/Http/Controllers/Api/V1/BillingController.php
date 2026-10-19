<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Actions\ChangePaymentMethod;
use App\Domain\Billing\Actions\RequestCancellation;
use App\Domain\Billing\Actions\RevokeCancellation;
use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Actions\WithdrawSubscription;
use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\Asaas\AsaasException;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\BillingCustomer;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Billing\SubscriptionAccess;
use App\Domain\Evaluation\Models\CourtesyRevocation;
use App\Domain\Evaluation\Models\EvaluationGrant;
use App\Domain\Legal\ContractingDocuments;
use App\Domain\Legal\LegalAcceptances;
use App\Domain\Legal\Models\LegalDocument;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\TenantContext;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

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
        $access = SubscriptionAccess::evaluate($subscription, now()->toImmutable(), EvaluationGrant::current());
        $gateway = $gateways->current();

        return response()->json(['data' => [
            'access' => [
                'level' => $access->level->value,
                'reason' => $access->reason,
                'enforced' => $access->enforced,
                // Pagamento em atraso: acesso completo até este instante (tolerância de 7 dias).
                'grace_until' => $access->graceUntil?->toIso8601String(),
                'grace_days' => SubscriptionAccess::GRACE_DAYS,
            ],
            'gateway' => $gateway === null
                ? ['available' => false, 'simulated' => false, 'provider' => null, 'requires_document' => false, 'payment_methods' => []]
                : [
                    'available' => true,
                    'simulated' => $gateway->isSimulated(),
                    'provider' => $gateway->name(),
                    // Asaas: CPF/CNPJ do pagador e escolha entre cartão recorrente e Pix mensal.
                    'requires_document' => $gateway->name() === AsaasGateway::NAME,
                    'payment_methods' => $gateway->name() === AsaasGateway::NAME
                        ? array_map(fn (PaymentMethod $method) => $method->value, PaymentMethod::cases())
                        : [],
                ],
            'subscription' => $subscription === null ? null : $this->subscriptionPayload($subscription),
            // Licença gratuita da Nissitech, inclusive encerrada para informar o titular.
            'license' => $this->licensePayload(),
            'plans' => Plan::query()->offered()->get()->map(fn (Plan $plan) => $this->planPayload($plan))->all(),
        ]]);
    }

    public function subscribe(Request $request, TenantContext $context, GatewayRegistry $gateways, StartSubscription $start, ContractingDocuments $documents, LegalAcceptances $acceptances): JsonResponse
    {
        if ($context->membership()->role !== MembershipRole::Owner) {
            throw new AccessDeniedHttpException;
        }

        $gateway = $gateways->current() ?? throw ApiProblem::billingUnavailable();
        $documents->ensureReadyFor($gateway);

        // Provedor real (Asaas): forma de pagamento e CPF/CNPJ do pagador são obrigatórios.
        // O documento vai direto ao provedor e não é gravado no N1Rota.
        $real = $gateway->name() === AsaasGateway::NAME;
        $validated = $request->validate([
            'plan_code' => ['required', 'string', Rule::exists(Plan::class, 'code')->where('status', 'active')],
            // Aceite explícito, separado de qualquer consentimento opcional.
            'accept_terms' => ['required', 'accepted'],
            'payment_method' => [Rule::requiredIf($real), 'nullable', Rule::enum(PaymentMethod::class)],
            'document' => [Rule::requiredIf($real), 'nullable', 'string', 'regex:/^(\d{11}|\d{14})$/'],
        ], [
            'accept_terms.required' => 'Para assinar, aceite os Termos de Uso, a Política de Privacidade e o Contrato de Assinatura.',
            'accept_terms.accepted' => 'Para assinar, aceite os Termos de Uso, a Política de Privacidade e o Contrato de Assinatura.',
            'document.regex' => 'Informe o CPF (11 dígitos) ou CNPJ (14 dígitos), só números.',
        ], attributes: ['plan_code' => 'plano', 'payment_method' => 'forma de pagamento', 'document' => 'CPF ou CNPJ']);

        $plan = Plan::query()->offered()->where('code', $validated['plan_code'])->sole();
        $customer = new BillingCustomer($request->user()->name, $request->user()->email, $validated['document'] ?? null);
        $method = isset($validated['payment_method']) ? PaymentMethod::from($validated['payment_method']) : null;

        try {
            [$subscription, $checkoutUrl] = $start->handle($plan, $gateway, $documents->contract(), $method, $customer);
        } catch (AsaasException $exception) {
            report($exception);
            throw ApiProblem::providerError();
        }
        $acceptances->record('in_app', $request->user()->id, null, $request);

        return response()->json(['data' => [
            ...$this->subscriptionPayload($subscription->load('plan')),
            'checkout_url' => $checkoutUrl,
        ]], 201);
    }

    /**
     * Código Pix (QR Code e copia e cola) da cobrança PENDENTE mais recente da
     * assinatura da própria conta. Gerar o código não é pagamento: a confirmação
     * só chega pelo webhook do provedor.
     */
    public function pixCode(TenantContext $context, GatewayRegistry $gateways): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        $gateway = $gateways->forProvider($subscription->provider);

        if (! $gateway instanceof AsaasGateway || $subscription->payment_method !== PaymentMethod::Pix) {
            throw new NotFoundHttpException;
        }

        $pending = $subscription->transactions()
            ->where('status', 'pending')
            ->latest('occurred_at')
            ->first() ?? throw new NotFoundHttpException;

        try {
            $code = $gateway->pixCode($pending->provider_reference);
        } catch (AsaasException $exception) {
            report($exception);
            throw ApiProblem::providerError();
        }

        return response()->json(['data' => [
            'amount' => $pending->amount,
            'currency' => $pending->currency,
            ...$code,
        ]]);
    }

    /**
     * Troca de forma de pagamento (cartão ↔ Pix) a partir da próxima cobrança,
     * sem cobrança extra. Para cartão, devolve a fatura da próxima cobrança, onde
     * o titular informa o cartão (o N1Rota nunca recebe dados de cartão).
     */
    public function changePaymentMethod(Request $request, TenantContext $context, ChangePaymentMethod $change): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        $validated = $request->validate([
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'confirm' => ['required', 'accepted'],
        ], attributes: ['payment_method' => 'forma de pagamento', 'confirm' => 'confirmação']);

        try {
            $url = $change->handle($subscription, PaymentMethod::from($validated['payment_method']), EventSource::User);
        } catch (AsaasException $exception) {
            report($exception);
            throw ApiProblem::providerError();
        }

        return response()->json(['data' => [
            ...$this->subscriptionPayload($subscription->refresh()->load('plan')),
            'checkout_url' => $url,
        ]]);
    }

    /** Cancelamento pedido pelo titular da conta (confirmação explícita na tela). */
    public function cancel(Request $request, TenantContext $context, RequestCancellation $cancel): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        $request->validate(['confirm' => ['required', 'accepted']], attributes: ['confirm' => 'confirmação']);

        try {
            $outcome = $cancel->handle($subscription, EventSource::User);
        } catch (AsaasException $exception) {
            report($exception);
            throw ApiProblem::providerError();
        }

        return response()->json(['data' => [
            ...$this->subscriptionPayload($subscription->refresh()->load('plan')),
            'outcome' => $outcome,
        ]]);
    }

    /** Desistência em até 7 dias (CDC, art. 49): encerra já e pede o estorno ao provedor. */
    public function withdraw(Request $request, TenantContext $context, WithdrawSubscription $withdraw, SimulatedProviderEvents $simulated): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        $request->validate(['confirm' => ['required', 'accepted']], attributes: ['confirm' => 'confirmação']);

        try {
            $reference = $withdraw->handle($subscription, EventSource::User);
        } catch (AsaasException $exception) {
            report($exception);
            throw ApiProblem::providerError();
        }
        // Provedor simulado: confirma o estorno como faria um provedor real (webhook assinado).
        if ($subscription->provider === SimulatedGateway::NAME && $simulated->available()) {
            $simulated->emit($subscription, ProviderEventType::PaymentRefunded, ['payment_reference' => $reference]);
        }

        return response()->json(['data' => $this->subscriptionPayload(SubscriptionAccess::currentSubscription())]);
    }

    public function revokeCancellation(TenantContext $context, RevokeCancellation $revoke): JsonResponse
    {
        $subscription = $this->ownedOpenSubscription($context);
        try {
            $revoke->handle($subscription, EventSource::User);
        } catch (AsaasException $exception) {
            report($exception);
            throw ApiProblem::providerError();
        }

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
            'payment_method' => $subscription->payment_method?->value,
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
                'billing_anchor_day' => $subscription->billing_anchor_day,
                // Versão exata do Contrato de Assinatura aceita (quando havia uma publicada).
                'document' => $this->contractDocument($subscription),
            ],
            'cancellation' => [
                'requested_at' => $subscription->cancel_requested_at?->toIso8601String(),
                'effective_at' => $subscription->cancel_at?->toIso8601String(),
                'source' => $subscription->cancel_source,
            ],
            // Próxima cobrança (vencimento): assinatura ativa ou em atraso, sem cancelamento pedido.
            'next_charge_at' => in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true) && $subscription->cancel_requested_at === null
                ? $subscription->current_period_end?->toIso8601String()
                : null,
            'actions' => [
                'can_cancel' => $subscription->status->isOpen() && ! $subscription->hasScheduledCancellation(),
                'can_revoke_cancellation' => $subscription->hasScheduledCancellation() && $subscription->cancel_at?->isFuture() === true,
                // Direito de arrependimento: até 7 dias após o primeiro pagamento aprovado.
                'can_withdraw' => WithdrawSubscription::available($subscription, now()->toImmutable()),
                'withdrawal_until' => WithdrawSubscription::firstPayment($subscription)?->occurred_at->addDays(WithdrawSubscription::DAYS)->toIso8601String(),
                // Plano único: não há troca de plano.
                'can_change_plan' => false,
                // Cartão ↔ Pix a partir da próxima cobrança (assinatura ativa, sem cancelamento pedido).
                'can_update_payment_method' => ChangePaymentMethod::available($subscription),
            ],
            'history' => $subscription->events()->get()->map(fn ($event) => [
                'from_status' => $event->from_status?->value,
                'to_status' => $event->to_status->value,
                'source' => $event->source->value,
                'reason' => in_array($event->reason, ['cancel_requested', 'cancel_revoked', 'cancel_effective', 'withdrawal', 'account_deletion', 'payment_method_changed'], true) ? $event->reason : null,
                'occurred_at' => $event->occurred_at->toIso8601String(),
            ])->all(),
            'transactions' => $subscription->transactions()->limit(24)->get()->map(fn ($transaction) => [
                'id' => $transaction->id,
                // Primeiro pagamento aprovado = contratação; os seguintes = renovações.
                'kind' => $transaction->id === WithdrawSubscription::firstPayment($subscription)?->id || $transaction->status->value !== 'succeeded'
                    ? ($transaction->id === WithdrawSubscription::firstPayment($subscription)?->id ? 'first_payment' : 'charge')
                    : 'renewal',
                'status' => $transaction->status->value,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'is_simulated' => $transaction->is_simulated,
                'failure_reason' => $transaction->failure_reason,
                'occurred_at' => $transaction->occurred_at->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function licensePayload(): ?array
    {
        $grant = EvaluationGrant::current();

        return $grant !== null && $grant->isCourtesy() ? [
            'kind' => $grant->kind,
            'status' => $grant->status(now()->toImmutable()),
            'starts_at' => $grant->starts_at->toIso8601String(),
            'ends_at' => $grant->ends_at?->toIso8601String(),
            'ended_at' => $grant->isActive(now()->toImmutable()) ? null : $grant->endedAt()?->toIso8601String(),
            'months' => $grant->months,
            'revocation' => CourtesyRevocation::query()->where('grant_id', $grant->id)->where('state', 'scheduled')
                ->first(['notice_at', 'effective_at']),
        ] : null;
    }

    /** @return array{title: string, version: int, body_hash: string}|null */
    private function contractDocument(Subscription $subscription): ?array
    {
        $document = $subscription->contract_document_id === null ? null : LegalDocument::query()->find($subscription->contract_document_id);

        return $document === null ? null : ['title' => $document->title, 'version' => $document->version, 'body_hash' => (string) $subscription->contract_body_hash];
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
