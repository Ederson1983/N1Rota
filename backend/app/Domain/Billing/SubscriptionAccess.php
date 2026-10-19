<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Enums\AccessLevel;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Evaluation\Models\EvaluationGrant;
use Carbon\CarbonImmutable;

/**
 * Nível de acesso do tenant a partir da assinatura.
 *
 * Regras comerciais aprovadas:
 * - acesso completo com assinatura ativa dentro da vigência paga;
 * - tolerância de 7 dias após o vencimento, contados a partir do dia
 *   seguinte no horário de Brasília (vencimento 18 → acesso completo até o
 *   fim do dia 25), com acesso completo, esteja a cobrança ainda em
 *   processamento (ativa) ou já em atraso (past_due);
 * - depois disso, suspensão parcial: o titular segue consultando,
 *   exportando, corrigindo o cadastro e gerenciando a assinatura, e as
 *   operações de escrita ficam bloqueadas até o pagamento ser confirmado
 *   (a reativação é automática pelo evento do provedor).
 * Enquanto a cobrança não estiver habilitada (n1rota.billing.enforce),
 * todos têm acesso completo.
 *
 * Programa de Avaliação: concessão em vigor (pela data, sem depender do
 * scheduler) dá acesso completo sem cobrança: avaliação (15/30 dias) ou
 * licença gratuita da Nissitech (6/12 meses ou sem prazo). Não altera nem
 * substitui a assinatura; se houver assinatura ativa, ela prevalece.
 */
final class SubscriptionAccess
{
    public const GRACE_DAYS = 7;

    private const TIMEZONE = 'America/Sao_Paulo';

    public function __construct(
        public readonly AccessLevel $level,
        public readonly string $reason,
        public readonly bool $enforced,
        // Fim da tolerância (acesso completo até este instante) quando há atraso.
        public readonly ?CarbonImmutable $graceUntil = null,
    ) {}

    /** Fim da tolerância: 00h (Brasília) do 8º dia após o dia do vencimento. */
    public static function graceEndsAt(CarbonImmutable $dueAt): CarbonImmutable
    {
        return $dueAt->setTimezone(self::TIMEZONE)->startOfDay()->addDays(self::GRACE_DAYS + 1)->utc();
    }

    public static function evaluate(?Subscription $subscription, CarbonImmutable $now, ?EvaluationGrant $evaluation = null): self
    {
        $enforced = (bool) config('n1rota.billing.enforce');

        if (! $enforced) {
            return new self(AccessLevel::Full, 'billing_not_enforced', false);
        }

        $bySubscription = self::bySubscription($subscription, $now);

        if ($bySubscription->level !== AccessLevel::Full && $evaluation?->isActive($now)) {
            return new self(AccessLevel::Full, $evaluation->isCourtesy() ? 'courtesy_active' : 'evaluation_active', true);
        }

        return $bySubscription;
    }

    private static function bySubscription(?Subscription $subscription, CarbonImmutable $now): self
    {
        if ($subscription === null) {
            return new self(AccessLevel::ReadOnly, 'no_subscription', true);
        }

        if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)) {
            return new self(AccessLevel::ReadOnly, 'subscription_'.$subscription->status->value, true);
        }

        // Cancelamento com data marcada: o acesso termina na data, mesmo que o
        // aviso do provedor ainda não tenha chegado.
        if ($subscription->cancel_at !== null && $now->greaterThanOrEqualTo($subscription->cancel_at)) {
            return new self(AccessLevel::ReadOnly, 'subscription_canceled', true);
        }

        if ($subscription->status === SubscriptionStatus::Active && $subscription->isWithinPeriod($now)) {
            return new self(AccessLevel::Full, 'subscription_active', true);
        }

        // Vencida e não paga: tolerância a partir do vencimento (fim da vigência paga).
        if ($subscription->current_period_end !== null) {
            $graceUntil = self::graceEndsAt($subscription->current_period_end);

            return $now->lessThan($graceUntil)
                ? new self(AccessLevel::Full, 'grace_period', true, $graceUntil)
                : new self(AccessLevel::ReadOnly, 'payment_overdue', true, $graceUntil);
        }

        return new self(AccessLevel::ReadOnly, 'subscription_'.$subscription->status->value, true);
    }

    /** Assinatura em aberto do tenant corrente ou, se não houver, a mais recente. */
    public static function currentSubscription(): ?Subscription
    {
        return Subscription::query()
            ->with('plan')
            ->orderByRaw("case when status in ('canceled', 'expired') then 1 else 0 end")
            ->orderByDesc('created_at')
            ->first();
    }
}
