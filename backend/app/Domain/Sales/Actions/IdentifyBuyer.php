<?php

namespace App\Domain\Sales\Actions;

use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Plan;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\Attribution;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Models\Lead;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;

/**
 * Identificação rápida antes do checkout (nome e e-mail).
 *
 * - Visitante com e-mail novo: cria/atualiza o interessado e a intenção.
 * - E-mail que já tem conta: pede login (mesma regra do cadastro); a
 *   intenção nunca é associada a uma conta só pelo e-mail digitado.
 * - Motorista autenticado: a intenção fica ligada à conta e ao tenant dele.
 *
 * Uma intenção em aberto do mesmo interessado e plano é reaproveitada.
 */
final class IdentifyBuyer
{
    public function __construct(
        private readonly FunnelRecorder $funnel,
        private readonly GatewayRegistry $gateways,
    ) {}

    /**
     * @param  array<string, mixed>  $attributionInput
     * @param  array<string, mixed>  $consentInput
     * @return array{0: CheckoutIntent, 1: string|null} intenção e Event ID do Lead (null se já registrado)
     */
    public function handle(
        Plan $plan,
        ?User $user,
        ?string $name,
        ?string $email,
        array $attributionInput,
        array $consentInput,
    ): array {
        $consent = Attribution::consent($consentInput);
        $attribution = Attribution::sanitize($attributionInput, $consent['advertising']);
        $expiresAt = now()->toImmutable()->addHours((int) config('n1rota.sales.intent_ttl_hours'));

        return DB::transaction(function () use ($plan, $user, $name, $email, $attribution, $consent, $expiresAt): array {
            if ($user !== null) {
                $intent = $this->reusable(['user_id' => $user->getKey()], $plan) ?? CheckoutIntent::create([
                    'plan_id' => $plan->getKey(),
                    'user_id' => $user->getKey(),
                    'tenant_id' => $user->activeMemberships()->value('tenant_id'),
                    'attribution' => $attribution,
                    'consent' => $consent,
                    'expires_at' => $expiresAt,
                ]);
            } else {
                if (User::query()->where('email', $email)->exists()) {
                    throw new ApiProblem(409, 'account_exists', 'Este e-mail já tem uma conta no N1Rota. Entre para continuar a contratação.');
                }

                // Upsert atômico: dois envios simultâneos do mesmo e-mail não duplicam o interessado.
                $leadId = DB::scalar(
                    'insert into sales.leads (id, email, name, created_at, updated_at) values (gen_random_uuid(), ?, ?, now(), now())
                     on conflict (email) do update set name = excluded.name, updated_at = now() returning id',
                    [$email, $name],
                );

                $intent = $this->reusable(['lead_id' => $leadId], $plan) ?? CheckoutIntent::create([
                    'plan_id' => $plan->getKey(),
                    'lead_id' => $leadId,
                    'attribution' => $attribution,
                    'consent' => $consent,
                    'expires_at' => $expiresAt,
                ]);
            }

            // Retomada: atualiza consentimento e prazo; a atribuição original é preservada.
            if (! $intent->wasRecentlyCreated) {
                $intent->consent = $consent;
                $intent->expires_at = $expiresAt;
                if ($intent->attribution === [] && $attribution !== []) {
                    $intent->attribution = $attribution;
                }
                $intent->save();
            }

            // Provedor ativo define se a contratação é de teste (simulada) ou real.
            if ($intent->wasRecentlyCreated) {
                $intent->is_simulated = $this->gateways->current()?->isSimulated() ?? false;
                $intent->provider = $this->gateways->current()?->name();
                $intent->save();
            }

            $leadEventId = $this->funnel->record(FunnelEvent::Lead, $intent, isSimulated: $intent->is_simulated);

            return [$intent->load('plan', 'lead'), $leadEventId];
        });
    }

    /** @param  array<string, string>  $owner */
    private function reusable(array $owner, Plan $plan): ?CheckoutIntent
    {
        $now = now()->toImmutable();

        return CheckoutIntent::query()
            ->where($owner)
            ->where('plan_id', $plan->getKey())
            ->whereIn('status', [
                IntentStatus::Identified->value,
                IntentStatus::CheckoutOpen->value,
                IntentStatus::PaymentDeclined->value,
                IntentStatus::Abandoned->value,
                IntentStatus::PaymentPending->value,
            ])
            ->where('expires_at', '>', $now)
            ->latest()
            ->lockForUpdate()
            ->first();
    }
}
