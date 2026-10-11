<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\EarningLimits;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Requests\Finance\SaveEarningRequest;
use App\Http\Resources\EarningResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

/**
 * CRUD de ganhos (M02) aninhado ao perfil operacional. O tenant vem do
 * contexto autorizado; o vínculo ganho↔perfil é garantido pelo scoped
 * binding da rota e pela FK composta no banco.
 */
final class EarningController extends Controller
{
    public function index(MonthPeriodRequest $request, DriverProfile $profile): AnonymousResourceCollection
    {
        $this->authorize('viewAny', [Earning::class, $profile]);

        $period = $request->period();

        $earnings = $profile->earnings()
            ->whereBetween('work_date', [$period->start->toDateString(), $period->end->toDateString()])
            ->orderByDesc('work_date')
            ->orderByDesc('created_at')
            ->paginate(EarningLimits::PER_PAGE)
            ->withQueryString();

        return EarningResource::collection($earnings)->additional([
            'period' => ['month' => $period->month()],
        ]);
    }

    public function store(SaveEarningRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('create', [Earning::class, $profile]);

        $earning = $profile->earnings()->make($request->earningAttributes());
        $earning->created_by = $request->user()->getKey();
        $earning->save();

        return EarningResource::make($earning)
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    public function show(DriverProfile $profile, Earning $earning): EarningResource
    {
        $this->authorize('view', $earning);

        return EarningResource::make($earning);
    }

    public function update(SaveEarningRequest $request, DriverProfile $profile, Earning $earning): EarningResource
    {
        $this->authorize('update', $earning);

        $earning->fill($request->earningAttributes());
        $earning->updated_by = $request->user()->getKey();
        $earning->save();

        return EarningResource::make($earning);
    }

    public function destroy(Request $request, DriverProfile $profile, Earning $earning): Response
    {
        $this->authorize('delete', $earning);

        DB::transaction(function () use ($request, $earning): void {
            $earning->updated_by = $request->user()->getKey();
            $earning->save();
            $earning->delete();
        });

        return response()->noContent();
    }
}
