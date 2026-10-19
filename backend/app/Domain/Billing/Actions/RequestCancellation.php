<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\SubscriptionMailer;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Pedido de cancelamento (pelo assinante ou pela equipe):
 *
 * - assinatura ativa dentro da vigência: o provedor é avisado para não
 *   renovar e o acesso continua até o fim do período já pago; o encerramento
 *   efetivo chega como evento do provedor (cancelamento solicitado × efetivo);
 * - aguardando pagamento, com pagamento pendente ou suspensa: não há período
 *   pago a preservar e o cancelamento é imediato.
 *
 * Sem o provedor da assinatura disponível neste ambiente, nada é alterado:
 * cancelar só aqui deixaria o provedor cobrando.
 */
final class RequestCancellation
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly SubscriptionMailer $mailer,
    ) {}

    /**
     * @param  bool  $immediate  encerra já (ex.: exclusão da conta), sem esperar o fim da vigência
     * @return 'scheduled'|'canceled'
     */
    public function handle(Subscription $subscription, EventSource $source, bool $immediate = false, string $reason = 'cancel_requested'): string
    {
        if (! $subscription->status->isOpen()) {
            throw new ConflictHttpException('Esta assinatura já está encerrada.');
        }
        if (! $immediate && $subscription->hasScheduledCancellation()) {
            throw new ConflictHttpException('O cancelamento desta assinatura já foi solicitado.');
        }

        $gateway = $this->gateways->forProvider($subscription->provider)
            ?? throw ApiProblem::providerUnavailable();
        $now = now()->toImmutable();

        return DB::transaction(function () use ($subscription, $source, $gateway, $now, $immediate, $reason): string {
            $keepsPaidPeriod = ! $immediate
                && $subscription->status === SubscriptionStatus::Active
                && $subscription->current_period_end !== null
                && $subscription->current_period_end->greaterThan($now);

            // Provedor: sem renovação a partir do fim da vigência paga, ou encerramento já.
            $gateway->requestCancellation($subscription, $keepsPaidPeriod ? $subscription->current_period_end : null);

            $subscription->cancel_requested_at = $now;
            $subscription->cancel_source = $source->value;

            if ($keepsPaidPeriod) {
                $subscription->cancel_at = $subscription->current_period_end;
                $subscription->save();
                $subscription->recordMilestone($source, $reason);
                $this->mailer->send($subscription, SubscriptionUpdateNotification::CANCELLATION_SCHEDULED, $subscription->cancel_at);

                return 'scheduled';
            }

            $subscription->cancel_at = $now;
            $subscription->canceled_at = $now;
            $subscription->transitionTo(SubscriptionStatus::Canceled, $source, $reason);
            $this->mailer->send($subscription, SubscriptionUpdateNotification::ENDED, $now);

            return 'canceled';
        });
    }
}
