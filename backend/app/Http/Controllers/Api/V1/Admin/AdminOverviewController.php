<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\Queries\AdminReadModel;
use App\Domain\Admin\Queries\CommercialReports;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Visão geral executiva: clientes, assinaturas por status, MRR e sua
 * movimentação, churn, receita, conversão e alertas — só dados registrados,
 * reais ou simulados (nunca misturados).
 */
final class AdminOverviewController extends Controller
{
    use AdminRequests;

    public function __invoke(Request $request, CommercialReports $reports, GatewayRegistry $gateways, AdminReadModel $readModel): JsonResponse
    {
        $filters = $this->periodFilters($request);
        $gateway = $gateways->current();

        return response()->json(['data' => [
            'filters' => $this->periodPayload($filters),
            'gateway' => $gateway === null ? null : ['name' => $gateway->name(), 'simulated' => $gateway->isSimulated()],
            'billing_enforced' => (bool) config('n1rota.billing.enforce'),
            ...$reports->overview($filters, now()->toImmutable()),
            // Uso do app (agregado): só contagens, sem identificar quem.
            'activity' => $readModel->driverActivity(now()->toImmutable()),
        ]]);
    }
}
