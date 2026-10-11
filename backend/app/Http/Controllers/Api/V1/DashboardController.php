<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Queries\MonthlyEarningsSummary;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use Illuminate\Http\JsonResponse;

/**
 * Indicadores do Dashboard (M01). Nesta etapa cobre apenas os ganhos;
 * custos, despesas e parcelas entram com os respectivos módulos.
 */
final class DashboardController extends Controller
{
    public function __invoke(
        MonthPeriodRequest $request,
        DriverProfile $profile,
        MonthlyEarningsSummary $summary,
    ): JsonResponse {
        $this->authorize('viewAny', [Earning::class, $profile]);

        return response()->json([
            'data' => $summary->forProfile($profile, $request->period()),
        ]);
    }
}
