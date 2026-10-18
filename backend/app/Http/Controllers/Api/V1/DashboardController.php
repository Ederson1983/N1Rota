<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Mei\MeiYearAlert;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Queries\MonthlyEarningsSummary;
use App\Domain\Finance\Queries\MonthlyResultsSummary;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use Illuminate\Http\JsonResponse;

/**
 * Indicadores do Dashboard (M01): ganhos, custos operacionais e resultado
 * operacional. Despesas pessoais e parcelas entram com M06/M07.
 */
final class DashboardController extends Controller
{
    public function __invoke(
        MonthPeriodRequest $request,
        DriverProfile $profile,
        MonthlyEarningsSummary $earnings,
        MonthlyResultsSummary $results,
        TenantContext $context,
        MeiYearAlert $meiAlert,
    ): JsonResponse {
        $this->authorize('viewAny', [Earning::class, $profile]);

        $period = $request->period();

        return response()->json([
            'data' => [
                ...$earnings->forProfile($profile, $period),
                ...$results->forProfile($profile, $period, $context->tenant()->today()),
                // Limite do MEI (por CNPJ) no ano corrente: aviso só a partir de 75%.
                'mei_alert' => $meiAlert->forYear($context->tenant()->today()->year),
            ],
        ]);
    }
}
