<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\PaymentMethod;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\BillingCustomer;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Evaluation\Models\EvaluationGrant;
use App\Domain\Legal\Models\LegalDocument;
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
        return DB::transaction(function () use ($plan, $gateway, $contract, $paymentMethod, $customer): array {
            $subscription = $this->prepare($plan, $gateway, $contract, $paymentMethod);
            if ($subscription->provider_subscription_ref !== null) {
                return $this->resume($subscription, $gateway, $paymentMethod);
            }
            if ($paymentMethod !== null && $subscription->payment_method !== $paymentMethod) {
                $subscription->payment_method = $paymentMethod;
                $subscription->save();
            }
            $opened = $gateway->openSubscription($subscription, $subscription->plan, $customer);
            $subscription->provider_subscription_ref = $opened->reference;
            $subscription->save();

            return [$subscription, $opened->checkoutUrl];
        });
    }

    /** Persiste a referência local antes de comunicação externa no checkout público. */
    public function prepare(Plan $plan, PaymentGateway $gateway, ?LegalDocument $contract = null, ?PaymentMethod $paymentMethod = null): Subscription
    {
        DB::statement('select pg_advisory_xact_lock(hashtext(?))', ['evaluation.grants']);
        $license = EvaluationGrant::current();
        if ($license !== null && $license->isCourtesy() && $license->isActive(now()->toImmutable())) {
            throw new ConflictHttpException('Sua conta tem uma licença gratuita em vigor; a contratação fica disponível quando ela terminar.');
        }
        $open = Subscription::query()->whereNotIn('status', ['canceled', 'expired'])->first();
        if ($open !== null) {
            if ($open->status !== SubscriptionStatus::Pending || $open->provider !== $gateway->name()) {
                throw new ConflictHttpException('Já existe uma assinatura em aberto.');
            }

            return $open;
        }
        $subscription = new Subscription([
            'plan_id' => $plan->getKey(), 'provider' => $gateway->name(),
            'is_simulated' => $gateway->isSimulated(), 'payment_method' => $paymentMethod,
        ]);
        $subscription->applyContract($plan);
        $subscription->attachContract($contract);
        $subscription->save();
        $subscription->recordCreation(EventSource::User, 'Contratação do plano '.$plan->code);

        return $subscription;
    }

    /**
     * Reenvio da contratação (clique duplo, nova tentativa, volta do navegador):
     * a assinatura ainda aguardando o 1º pagamento é retomada, com a página de
     * pagamento da mesma cobrança, nunca criada outra vez. Forma de pagamento
     * diferente troca a da cobrança em aberto. Assinatura já paga: conflito.
     *
     * @return array{0: Subscription, 1: string|null}
     */
    private function resume(Subscription $open, PaymentGateway $gateway, ?PaymentMethod $paymentMethod): array
    {
        if ($open->status !== SubscriptionStatus::Pending || $open->provider !== $gateway->name()) {
            throw new ConflictHttpException('Já existe uma assinatura em aberto.');
        }

        if ($paymentMethod !== null && $open->payment_method !== $paymentMethod) {
            $gateway->changePaymentMethod($open, $paymentMethod);
            $open->payment_method = $paymentMethod;
            $open->save();
        }

        return [$open, $gateway->pendingCheckoutUrl($open)];
    }
}
