<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\Queries\AdminReadModel;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Plan;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Indicadores de cobrança e planos. Transações simuladas ficam fora dos
 * totais e aparecem apenas como contagem separada.
 */
final class AdminBillingController extends Controller
{
    private const WINDOW_DAYS = 30;

    public function __invoke(AdminReadModel $readModel, GatewayRegistry $gateways): JsonResponse
    {
        $gateway = $gateways->current();

        return response()->json(['data' => [
            'window_days' => self::WINDOW_DAYS,
            'indicators' => $readModel->indicators(now()->subDays(self::WINDOW_DAYS)->toImmutable()),
            'billing_enforced' => (bool) config('n1rota.billing.enforce'),
            'gateway' => $gateway === null ? null : ['name' => $gateway->name(), 'simulated' => $gateway->isSimulated()],
            'plans' => Plan::query()->orderBy('status')->orderBy('code')->get()->map(fn (Plan $plan) => [
                'code' => $plan->code,
                'name' => $plan->name,
                'price_amount' => $plan->price_amount,
                'currency' => $plan->currency,
                'billing_interval' => $plan->billing_interval->value,
                'status' => $plan->status->value,
            ])->all(),
        ]]);
    }
}
