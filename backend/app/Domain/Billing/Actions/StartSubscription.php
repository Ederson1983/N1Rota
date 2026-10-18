<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Gateway\BillingCustomer;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Legal\Models\LegalDocument;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Contratação: cria a assinatura pendente no tenant corrente e a abre no
 * provedor. Ela só fica ativa quando o provedor confirmar o pagamento.
 */
final class StartSubscription
{
    /** @return array{0: Subscription, 1: string|null} assinatura e página de pagamento do provedor */
    public function handle(
        Plan $plan,
        PaymentGateway $gateway,
        ?LegalDocument $contract = null,
        ?PaymentMethod $paymentMethod = null,
        ?BillingCustomer $customer = null,
    ): array {
        if (Subscription::query()->whereNotIn('status', ['canceled', 'expired'])->exists()) {
            throw new ConflictHttpException('Já existe uma assinatura em aberto.');
        }

        try {
            return DB::transaction(function () use ($plan, $gateway, $contract, $paymentMethod, $customer): array {
                $subscription = new Subscription([
                    'plan_id' => $plan->getKey(),
                    'provider' => $gateway->name(),
                    'is_simulated' => $gateway->isSimulated(),
                    'payment_method' => $paymentMethod,
                ]);
                $subscription->applyContract($plan);
                $subscription->attachContract($contract);
                $subscription->save();

                $opened = $gateway->openSubscription($subscription, $plan, $customer);
                $subscription->provider_subscription_ref = $opened->reference;
                $subscription->save();
                $subscription->recordCreation(EventSource::User, 'Contratação do plano '.$plan->code);

                return [$subscription, $opened->checkoutUrl];
            });
        } catch (UniqueConstraintViolationException) {
            // Duas contratações simultâneas: o índice parcial garante uma só.
            throw new ConflictHttpException('Já existe uma assinatura em aberto.');
        }
    }
}
