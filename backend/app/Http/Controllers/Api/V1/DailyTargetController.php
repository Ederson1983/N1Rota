<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Queries\DailyTargetQuery;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Resources\FinancialSettingsResource;
use Illuminate\Http\JsonResponse;

/** Régua do Dia (M03): cálculo autoritativo no servidor. */
final class DailyTargetController extends Controller
{
    public function __invoke(
        MonthPeriodRequest $request,
        DriverProfile $profile,
        DailyTargetQuery $query,
        TenantContext $context,
    ): JsonResponse {
        $this->authorize('view', $profile);

        $period = $request->period();
        $evaluation = $query->forProfile($profile, $period, $context->tenant()->today());

        return response()->json([
            'data' => [
                'month' => $period->month(),
                'configured' => $evaluation !== null,
                'settings' => $evaluation === null ? null : FinancialSettingsResource::make($evaluation->settings),
                'result' => $evaluation?->result->toArray(),
                'sources' => $evaluation?->sources,
            ],
        ]);
    }
}
