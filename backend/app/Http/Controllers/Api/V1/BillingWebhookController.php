<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Actions\ApplyProviderEvent;
use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\WebhookInbox;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Throwable;

/**
 * Webhooks dos provedores de pagamento.
 *
 * 1. Autentica (assinatura do provedor); sem assinatura válida nada é gravado.
 * 2. Registra na caixa idempotente; reentrega de evento concluído responde
 *    200 sem reprocessar.
 * 3. Processa com o evento bloqueado (entregas simultâneas não duplicam).
 * Falhas respondem 500 para o provedor reenviar.
 */
final class BillingWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        string $provider,
        GatewayRegistry $gateways,
        WebhookInbox $inbox,
        ApplyProviderEvent $apply,
    ): JsonResponse {
        $gateway = $gateways->forProvider($provider) ?? throw new NotFoundHttpException;

        try {
            $event = $gateway->parseWebhook($request);
        } catch (InvalidWebhookSignature) {
            throw ApiProblem::invalidWebhookSignature();
        } catch (InvalidArgumentException) {
            throw new UnprocessableEntityHttpException;
        }

        $eventId = $inbox->record($gateway->name(), $event);

        if ($eventId === null) {
            return $this->accepted('duplicate');
        }

        try {
            $status = DB::transaction(function () use ($inbox, $apply, $gateway, $event, $eventId): string {
                if (! $inbox->claim($eventId)) {
                    return 'duplicate';
                }

                $outcome = $apply->handle($gateway, $event, $eventId);
                $inbox->mark($eventId, $outcome['status'], $outcome['note'], $outcome['subscription_id']);

                return $outcome['status'];
            });
        } catch (Throwable $exception) {
            $inbox->mark($eventId, WebhookInbox::FAILED, class_basename($exception));

            throw $exception;
        }

        return $this->accepted($status);
    }

    private function accepted(string $status): JsonResponse
    {
        return response()->json(['data' => ['status' => $status]]);
    }
}
