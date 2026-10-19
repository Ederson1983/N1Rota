<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Actions\ApplyProviderEvent;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\WebhookEvent;
use App\Domain\Sales\Actions\ApplyCheckoutEvent;
use App\Domain\Sales\CommercialActivation;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Processamento de um evento já autenticado do provedor:
 *
 * 1. Registra na caixa idempotente; evento concluído antes não é reprocessado.
 * 2. Processa com o evento bloqueado (entregas simultâneas não duplicam).
 * 3. Primeiro pagamento de checkout (conta ainda inexistente) vai para o funil
 *    comercial; os demais eventos, para a assinatura existente.
 *
 * Falhas marcam o evento como "failed" e propagam a exceção (o provedor reenvia).
 */
final class ProcessWebhook
{
    public function __construct(
        private readonly WebhookInbox $inbox,
        private readonly ApplyProviderEvent $apply,
        private readonly ApplyCheckoutEvent $applyCheckout,
    ) {}

    /** @return string processed, ignored ou duplicate */
    public function handle(PaymentGateway $gateway, WebhookEvent $event): string
    {
        $eventId = $this->inbox->record($gateway->name(), $event);

        if ($eventId === null) {
            return 'duplicate';
        }

        try {
            return DB::transaction(function () use ($gateway, $event, $eventId): string {
                if (! $this->inbox->claim($eventId)) {
                    return 'duplicate';
                }

                $outcome = $event->checkoutReference !== null
                    ? $this->applyCheckout->handle($gateway, $event, $eventId)
                    : $this->apply->handle($gateway, $event, $eventId);
                if ($event->checkoutReference === null) {
                    app(CommercialActivation::class)->apply($gateway, $event, $outcome['subscription_id']);
                }
                $this->inbox->mark($eventId, $outcome['status'], $outcome['note'], $outcome['subscription_id']);

                return $outcome['status'];
            });
        } catch (Throwable $exception) {
            $this->inbox->mark($eventId, WebhookInbox::FAILED, class_basename($exception));

            throw $exception;
        }
    }
}
