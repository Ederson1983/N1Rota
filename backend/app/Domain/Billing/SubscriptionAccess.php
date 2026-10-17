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
 * Regra literal, sem política comercial inventada: acesso completo somente
 * com assinatura ativa dentro da vigência informada pelo provedor. Fora
 * disso o acesso é de leitura: o titular segue consultando, exportando,
 * corrigindo e excluindo os próprios dados. Enquanto a cobrança não estiver
 * habilitada (n1rota.billing.enforce), todos têm acesso completo.
 *
 * Programa de Avaliação: concessão em vigor (pela data, sem depender do
 * scheduler) dá acesso completo sem cobrança. Não altera nem substitui a
 * assinatura; se houver assinatura ativa, ela prevalece.
 */
final class SubscriptionAccess
{
    public function __construct(
        public readonly AccessLevel $level,
        public readonly string $reason,
        public readonly bool $enforced,
    ) {}

    public static function evaluate(?Subscription $subscription, CarbonImmutable $now, ?EvaluationGrant $evaluation = null): self
    {
        $enforced = (bool) config('n1rota.billing.enforce');

        if (! $enforced) {
            return new self(AccessLevel::Full, 'billing_not_enforced', false);
        }

        $bySubscription = self::bySubscription($subscription, $now);

        if ($bySubscription->level !== AccessLevel::Full && $evaluation?->isActive($now)) {
            return new self(AccessLevel::Full, 'evaluation_active', true);
        }

        return $bySubscription;
    }

    private static function bySubscription(?Subscription $subscription, CarbonImmutable $now): self
    {
        if ($subscription === null) {
            return new self(AccessLevel::ReadOnly, 'no_subscription', true);
        }

        if ($subscription->status !== SubscriptionStatus::Active) {
            return new self(AccessLevel::ReadOnly, 'subscription_'.$subscription->status->value, true);
        }

        // Cancelamento com data marcada: o acesso termina na data, mesmo que o
        // aviso do provedor ainda não tenha chegado.
        if ($subscription->cancel_at !== null && $now->greaterThanOrEqualTo($subscription->cancel_at)) {
            return new self(AccessLevel::ReadOnly, 'subscription_canceled', true);
        }

        return $subscription->isWithinPeriod($now)
            ? new self(AccessLevel::Full, 'subscription_active', true)
            : new self(AccessLevel::ReadOnly, 'period_ended', true);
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
