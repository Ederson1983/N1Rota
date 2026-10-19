<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\SubscriptionMailer;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Troca entre cartão (recorrência automática) e Pix (pagamento manual mensal),
 * valendo a partir da próxima cobrança em aberto. O período já pago não muda e
 * nenhuma cobrança extra é criada: o provedor altera a cobrança em aberto.
 */
final class ChangePaymentMethod
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly SubscriptionMailer $mailer,
    ) {}

    public static function available(Subscription $subscription): bool
    {
        return $subscription->payment_method !== null
            && in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::PastDue], true)
            && ! $subscription->hasScheduledCancellation();
    }

    /** @return string|null página da próxima cobrança, quando o titular precisa agir nela (cartão) */
    public function handle(Subscription $subscription, PaymentMethod $method, EventSource $source): ?string
    {
        if (! self::available($subscription)) {
            throw new ConflictHttpException('A forma de pagamento só pode ser trocada com a assinatura ativa e sem cancelamento pedido.');
        }
        if ($subscription->payment_method === $method) {
            throw new ConflictHttpException('Esta já é a forma de pagamento da assinatura.');
        }

        $gateway = $this->gateways->forProvider($subscription->provider) ?? throw ApiProblem::providerUnavailable();

        return DB::transaction(function () use ($subscription, $method, $source, $gateway): ?string {
            $url = $gateway->changePaymentMethod($subscription, $method);

            $subscription->payment_method = $method;
            $subscription->save();
            $subscription->recordMilestone($source, 'payment_method_changed');
            $this->mailer->send($subscription, SubscriptionUpdateNotification::PAYMENT_METHOD_CHANGED, $subscription->current_period_end);

            return $url;
        });
    }
}
