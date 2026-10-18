<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\Exceptions\IgnorableWebhook;
use App\Domain\Billing\Exceptions\InvalidWebhookSignature;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\ProcessWebhook;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Webhooks dos provedores de pagamento.
 *
 * 1. Autentica (assinatura do provedor); sem assinatura válida nada é gravado.
 * 2. Registra e processa de forma idempotente (ProcessWebhook); reentrega de
 *    evento concluído responde 200 sem reprocessar.
 * Falhas respondem 500 para o provedor reenviar.
 */
final class BillingWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, GatewayRegistry $gateways, ProcessWebhook $process): JsonResponse
    {
        $gateway = $gateways->forProvider($provider) ?? throw new NotFoundHttpException;

        try {
            $event = $gateway->parseWebhook($request);
        } catch (InvalidWebhookSignature) {
            throw ApiProblem::invalidWebhookSignature();
        } catch (IgnorableWebhook) {
            // Autêntico, mas sem efeito aqui: 200 para o provedor não reenviar.
            return response()->json(['data' => ['status' => 'ignored']]);
        } catch (InvalidArgumentException) {
            throw new UnprocessableEntityHttpException;
        }

        return response()->json(['data' => ['status' => $process->handle($gateway, $event)]]);
    }
}
