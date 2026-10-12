<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Contratação: cria a assinatura pendente no tenant corrente e a abre no
 * provedor. Ela só fica ativa quando o provedor confirmar o pagamento.
 */
final class StartSubscription
{
    public function handle(Plan $plan, PaymentGateway $gateway): Subscription
    {
        if (Subscription::query()->whereNotIn('status', ['canceled', 'expired'])->exists()) {
            throw new ConflictHttpException('Já existe uma assinatura em aberto.');
        }

        try {
            return DB::transaction(function () use ($plan, $gateway): Subscription {
                $subscription = new Subscription([
                    'plan_id' => $plan->getKey(),
                    'provider' => $gateway->name(),
                    'is_simulated' => $gateway->isSimulated(),
                ]);
                $subscription->save();

                $subscription->provider_subscription_ref = $gateway->openSubscription($subscription, $plan);
                $subscription->save();
                $subscription->recordCreation(EventSource::User, 'Contratação do plano '.$plan->code);

                return $subscription;
            });
        } catch (UniqueConstraintViolationException) {
            // Duas contratações simultâneas: o índice parcial garante uma só.
            throw new ConflictHttpException('Já existe uma assinatura em aberto.');
        }
    }
}
