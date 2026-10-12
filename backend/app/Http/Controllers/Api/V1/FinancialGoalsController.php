<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\FinancialGoals;
use App\Domain\Finance\Queries\GoalProgressQuery;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Requests\Finance\SaveFinancialGoalsRequest;
use Illuminate\Http\JsonResponse;

/** Metas (M04): definição por competência e progresso calculado no servidor. */
final class FinancialGoalsController extends Controller
{
    public function show(
        MonthPeriodRequest $request,
        DriverProfile $profile,
        GoalProgressQuery $query,
        TenantContext $context,
    ): JsonResponse {
        $this->authorize('view', $profile);

        return $this->progress($request, $profile, $query, $context);
    }

    public function update(
        SaveFinancialGoalsRequest $request,
        DriverProfile $profile,
        GoalProgressQuery $query,
        TenantContext $context,
    ): JsonResponse {
        $this->authorize('configure', $profile);

        $goals = FinancialGoals::forMonth($profile, $request->period());
        $goals->fill($request->goalAttributes());
        $goals->updated_by = $request->user()->getKey();
        $goals->save();

        return $this->progress($request, $profile, $query, $context);
    }

    private function progress(
        MonthPeriodRequest $request,
        DriverProfile $profile,
        GoalProgressQuery $query,
        TenantContext $context,
    ): JsonResponse {
        $period = $request->period();

        return response()->json([
            'data' => [
                'month' => $period->month(),
                ...$query->forProfile($profile, $period, $context->tenant()->today()),
            ],
        ]);
    }
}
