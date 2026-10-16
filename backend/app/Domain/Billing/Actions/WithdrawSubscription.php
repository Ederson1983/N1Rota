<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Http\ApiProblem;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Direito de arrependimento (CDC, art. 49): até 7 dias após o primeiro
 * pagamento aprovado, o assinante desiste da contratação. A assinatura é
 * encerrada na hora e o estorno do pagamento é pedido ao provedor; o estorno
 * só é registrado quando o provedor o confirma (evento payment_refunded).
 */
final class WithdrawSubscription
{
    public const DAYS = 7;

    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly RequestCancellation $cancel,
    ) {}

    public static function firstPayment(Subscription $subscription): ?PaymentTransaction
    {
        return PaymentTransaction::withoutGlobalScope(TenantScope::class)
            ->where('subscription_id', $subscription->getKey())
            ->where('status', 'succeeded')
            ->orderBy('occurred_at')
            ->first();
    }

    public static function available(Subscription $subscription, CarbonImmutable $now): bool
    {
        $first = self::firstPayment($subscription);

        return $subscription->status->isOpen() && $first !== null && $now->lessThanOrEqualTo($first->occurred_at->addDays(self::DAYS));
    }

    /** @return string referência do pagamento cujo estorno foi pedido */
    public function handle(Subscription $subscription, EventSource $source): string
    {
        if (! self::available($subscription, now()->toImmutable())) {
            throw new ConflictHttpException('O prazo de 7 dias para desistir da contratação terminou. Você ainda pode cancelar a renovação.');
        }

        $gateway = $this->gateways->forProvider($subscription->provider) ?? throw ApiProblem::providerUnavailable();
        $payment = self::firstPayment($subscription);
        $gateway->requestRefund($subscription, $payment->provider_reference);
        $this->cancel->handle($subscription, $source, immediate: true, reason: 'withdrawal');

        return $payment->provider_reference;
    }
}
