<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Gateway\Asaas\AsaasException;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Plan;
use App\Domain\Identity\Models\User;
use App\Domain\Legal\ContractingDocuments;
use App\Domain\Legal\LegalAcceptances;
use App\Domain\Legal\Models\LegalDocument;
use App\Domain\Sales\Actions\IdentifyBuyer;
use App\Domain\Sales\Actions\OpenCheckout;
use App\Domain\Sales\ActivationTokens;
use App\Domain\Sales\CommercialActivation;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Notifications\ResumeCheckoutNotification;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Rules\AcceptsMail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function Illuminate\Support\defer;

/**
 * Funil de contratação: oferta, identificação rápida, checkout e situação.
 *
 * A intenção é endereçada por um identificador público aleatório; o estado
 * vem sempre do servidor (recarregar, trocar de navegador ou voltar do
 * checkout externo não depende de nada guardado no navegador). Valor, moeda
 * e período vêm do plano cadastrado; nada disso é aceito do navegador.
 */
final class CheckoutIntentController extends Controller
{
    /** Plano em oferta para a página de vendas (padrão ou indicado por código). */
    public function offer(Request $request, GatewayRegistry $gateways): JsonResponse
    {
        $plan = $this->offeredPlan($request->query('plano'));
        $gateway = $gateways->current();

        return response()->json(['data' => [
            'plan' => $plan === null ? null : $this->planPayload($plan),
            'checkout_available' => $plan !== null && $gateway !== null,
            'simulated' => $gateway?->isSimulated() ?? false,
            'provider' => $gateway?->name(),
            // Contratação real só com os termos publicados (ver ContractingDocuments).
            'legal_ready' => $gateway !== null && ($gateway->isSimulated() || app(ContractingDocuments::class)->missing() === []),
            // Versões vigentes que o comprador aceita ao continuar.
            'legal_documents' => LegalDocument::query()->published()->orderBy('type')->get()->map(fn (LegalDocument $document): array => [
                'type' => $document->type,
                'title' => $document->title,
                'version' => $document->version,
            ])->all(),
        ]]);
    }

    public function store(Request $request, IdentifyBuyer $identify, GatewayRegistry $gateways, LegalAcceptances $acceptances, ContractingDocuments $documents): JsonResponse
    {
        $gateway = $gateways->current() ?? throw ApiProblem::billingUnavailable();
        $documents->ensureReadyFor($gateway);
        $user = $this->authenticatedUser($request);

        $request->merge([
            'name' => trim((string) $request->input('name')),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
        ]);
        $validated = $request->validate([
            'plan_code' => ['nullable', 'string', 'max:40'],
            'name' => $user === null ? ['required', 'string', 'min:2', 'max:120'] : ['nullable'],
            'email' => $user === null ? ['required', 'string', 'email', 'max:254', new AcceptsMail] : ['nullable'],
            'attribution' => ['nullable', 'array'],
            'consent' => ['nullable', 'array'],
            // Aceite dos documentos legais: explícito e separado do consentimento de marketing.
            'accept_terms' => ['required', 'accepted'],
        ], [
            'accept_terms.required' => 'Para continuar, aceite os Termos de Uso e a Política de Privacidade.',
            'accept_terms.accepted' => 'Para continuar, aceite os Termos de Uso e a Política de Privacidade.',
        ], attributes: ['name' => 'nome', 'email' => 'e-mail', 'plan_code' => 'plano']);

        $plan = $this->offeredPlan($validated['plan_code'] ?? null)
            ?? throw new ApiProblem(422, 'plan_unavailable', 'Este plano não está disponível para contratação.');

        [$intent, $leadEventId] = $identify->handle(
            $plan,
            $user,
            $validated['name'] ?? null,
            $validated['email'] ?? null,
            (array) ($validated['attribution'] ?? []),
            (array) ($validated['consent'] ?? []),
        );

        $acceptances->record('checkout', $user?->id, $intent->id, $request);

        return response()->json(['data' => [...$this->payload($intent), 'lead_event_id' => $leadEventId]], 201);
    }

    public function show(string $publicId): JsonResponse
    {
        return response()->json(['data' => $this->payload($this->find($publicId))]);
    }

    public function checkout(Request $request, string $publicId, OpenCheckout $open, GatewayRegistry $gateways, ContractingDocuments $documents, LegalAcceptances $acceptances): JsonResponse
    {
        $gateway = $gateways->current() ?? throw ApiProblem::billingUnavailable();
        $documents->ensureReadyFor($gateway);
        $intent = $this->find($publicId);
        $real = $gateway instanceof AsaasGateway;
        $validated = $request->validate($real ? [
            'payment_method' => [Rule::requiredIf($real), Rule::enum(PaymentMethod::class)],
            'document' => [Rule::requiredIf($real), 'string', 'regex:/^(\d{11}|\d{14})$/'],
            'accept_terms' => [Rule::requiredIf($real), 'accepted'],
        ] : []);
        if ($real) {
            $acceptances->record('checkout', $intent->user_id, $intent->id, $request);
        }
        try {
            $session = $open->handle($intent, $gateway,
                isset($validated['payment_method']) ? PaymentMethod::from($validated['payment_method']) : null,
                $validated['document'] ?? null);
        } catch (AsaasException) {
            throw ApiProblem::providerError();
        }

        return response()->json(['data' => [
            'checkout_url' => $session->checkout_url,
            'initiate_event_id' => $session->initiate_event_id,
            'expires_at' => $session->expires_at->toIso8601String(),
        ]]);
    }

    /** Novo link de ativação. Resposta sempre igual, para não revelar o estado da conta. */
    public function resendActivation(string $publicId, ActivationTokens $tokens): JsonResponse
    {
        $intent = $this->find($publicId);

        DB::transaction(function () use ($intent, $tokens): void {
            $intent = CheckoutIntent::query()->with(['plan', 'user'])->lockForUpdate()->find($intent->getKey());
            $user = $intent?->user;

            if ($intent !== null && $user !== null && app(CommercialActivation::class)->canActivate($intent)
                && ($user->isPendingCommercialActivation() || $user->email_verified_at === null)) {
                $tokens->issueAndSend($user, $intent);
            }
        });

        return response()->json(['data' => ['status' => 'sent_if_pending']], 202);
    }

    public function recover(Request $request): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'string', 'email', 'max:254']]);
        $email = mb_strtolower(trim($validated['email']));
        defer(function () use ($email): void {
            RateLimiter::attempt('commercial-resume:'.hash('sha256', $email), 1, function () use ($email): void {
                $user = User::query()->where('email', $email)->first();
                if ($user === null || ! $user->isPendingCommercialActivation()) {
                    return;
                }
                DB::transaction(function () use ($user): void {
                    $intent = CheckoutIntent::query()->where('user_id', $user->id)->latest('created_at')->lockForUpdate()->first();
                    if ($intent === null || $intent->status === IntentStatus::RequiresReview) {
                        return;
                    }
                    if (app(CommercialActivation::class)->canActivate($intent)) {
                        app(ActivationTokens::class)->issueAndSend($user, $intent);
                    } else {
                        $intent->expires_at = now()->addHours((int) config('n1rota.sales.intent_ttl_hours'));
                        if ($intent->status === IntentStatus::Expired) {
                            $intent->status = IntentStatus::Identified;
                        }
                        $intent->save();
                        DB::afterCommit(fn () => rescue(fn () => $user->notify(new ResumeCheckoutNotification($intent->public_id))));
                    }
                });
            }, 60);
        });

        return response()->json(['data' => ['message' => 'Se houver uma contratação pendente, enviaremos as instruções ao e-mail informado.']], 202);
    }

    private function find(string $publicId): CheckoutIntent
    {
        if (strlen($publicId) !== CheckoutIntent::PUBLIC_ID_LENGTH || ! ctype_alnum($publicId)) {
            throw new NotFoundHttpException;
        }

        return CheckoutIntent::query()->with(['plan', 'lead', 'user'])->where('public_id', $publicId)->firstOr(fn () => throw new NotFoundHttpException);
    }

    private function offeredPlan(mixed $code): ?Plan
    {
        $code = is_string($code) && $code !== '' ? $code : config('n1rota.sales.default_plan');
        $query = Plan::query()->offered();

        return is_string($code) && $code !== ''
            ? $query->where('code', $code)->first()
            : $query->first();
    }

    private function authenticatedUser(Request $request): ?User
    {
        $user = $request->hasSession() ? $request->user('sanctum') : null;

        return $user instanceof User && $user->isActive() ? $user : null;
    }

    /** @return array<string, mixed> */
    private function payload(CheckoutIntent $intent): array
    {
        $now = now()->toImmutable();
        $session = $intent->sessions()->first();
        $status = $intent->isExpired($now) ? IntentStatus::Expired : $intent->status;
        $purchaseEventId = $status->isPaid()
            ? DB::scalar("select id from sales.funnel_events where intent_id = ? and event_name = 'purchase'", [$intent->getKey()])
            : null;

        return [
            'id' => $intent->public_id,
            'status' => $status->value,
            'plan' => $this->planPayload($intent->plan),
            'email_hint' => $this->maskEmail($intent->contactEmail()),
            'existing_account' => $intent->lead_id === null,
            'is_simulated' => $intent->is_simulated,
            'provider' => $intent->provider,
            'commercial_registration' => $intent->user?->commercial_registration === true,
            'checkout' => $session === null ? null : [
                'status' => $session->status->value,
                'reusable' => $session->isUsable($now),
                'expires_at' => $session->expires_at->toIso8601String(),
            ],
            'purchase_event_id' => $purchaseEventId,
            'expires_at' => $intent->expires_at->toIso8601String(),
            // Só em desenvolvimento: onde ver o e-mail de ativação (nenhum e-mail sai para a internet).
            'dev_mailbox_url' => config('n1rota.dev_mailbox_url'),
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
            'is_test' => (bool) $plan->is_test,
        ];
    }

    /** c****@g****.com: o suficiente para conferir, sem expor o endereço. */
    private function maskEmail(?string $email): ?string
    {
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $dot = strrpos($domain, '.');
        $host = $dot === false ? $domain : substr($domain, 0, $dot);
        $tld = $dot === false ? '' : substr($domain, $dot);

        return mb_substr($local, 0, 1).'****@'.mb_substr($host, 0, 1).'****'.$tld;
    }
}
