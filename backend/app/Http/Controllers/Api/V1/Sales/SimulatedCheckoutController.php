<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Domain\Sales\Models\CheckoutSession;
use App\Domain\Sales\SimulatedCheckoutProvider;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * SOMENTE local/testing (provedor "simulated" ativo): a página de checkout
 * hospedada do provedor simulado. Em qualquer outro ambiente, 404.
 */
final class SimulatedCheckoutController extends Controller
{
    public function show(string $reference, SimulatedCheckoutProvider $provider): JsonResponse
    {
        $session = $this->find($reference, $provider);
        $intent = $session->intent()->with('plan')->firstOrFail();

        return response()->json(['data' => [
            'reference' => $session->provider_reference,
            'status' => $session->status->value,
            'plan' => [
                'name' => $intent->plan->name,
                'price_amount' => $intent->plan->price_amount,
                'currency' => $intent->plan->currency,
                'billing_interval' => $intent->plan->billing_interval->value,
                'is_test' => (bool) $intent->plan->is_test,
            ],
            'return_path' => '/contratar/'.$intent->public_id,
            'simulated' => true,
        ]]);
    }

    public function complete(string $reference, string $outcome, SimulatedCheckoutProvider $provider): JsonResponse
    {
        $session = $this->find($reference, $provider);

        if (! array_key_exists($outcome, SimulatedCheckoutProvider::OUTCOMES)) {
            throw new NotFoundHttpException;
        }

        $status = $provider->deliver($session, $outcome);

        return response()->json(['data' => [
            'webhook' => $status,
            'return_path' => '/contratar/'.$session->intent()->value('public_id').'?retorno=1',
        ]]);
    }

    private function find(string $reference, SimulatedCheckoutProvider $provider): CheckoutSession
    {
        if ($provider->gateway() === null || preg_match('/^sim_chk_[0-9a-z]{26}$/', $reference) !== 1) {
            throw new NotFoundHttpException;
        }

        return CheckoutSession::query()
            ->where('provider', 'simulated')
            ->where('provider_reference', $reference)
            ->firstOr(fn () => throw new NotFoundHttpException);
    }
}
