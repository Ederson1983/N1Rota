<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\OperatingExpense;
use App\Domain\Finance\OperatingExpenseLimits;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\OperatingExpenseIndexRequest;
use App\Http\Requests\Finance\SaveOperatingExpenseRequest;
use App\Http\Resources\OperatingExpenseResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

/**
 * CRUD de custos operacionais (M05), no mesmo padrão dos ganhos: aninhado
 * ao perfil, tenant do contexto, exclusão lógica e rastreio de autoria.
 */
final class OperatingExpenseController extends Controller
{
    public function index(OperatingExpenseIndexRequest $request, DriverProfile $profile): AnonymousResourceCollection
    {
        $this->authorize('viewAny', [OperatingExpense::class, $profile]);

        $period = $request->period();
        $category = $request->category();

        $expenses = OperatingExpense::query()
            ->whereBelongsTo($profile, 'profile')
            ->whereBetween('expense_date', [$period->start->toDateString(), $period->end->toDateString()])
            ->when($category !== null, fn ($query) => $query->where('category', $category))
            ->orderByDesc('expense_date')
            ->orderByDesc('created_at')
            ->paginate(OperatingExpenseLimits::PER_PAGE)
            ->withQueryString();

        return OperatingExpenseResource::collection($expenses)->additional([
            'period' => ['month' => $period->month()],
        ]);
    }

    public function store(SaveOperatingExpenseRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('create', [OperatingExpense::class, $profile]);

        $expense = new OperatingExpense($request->expenseAttributes());
        $expense->profile_id = $profile->getKey();
        $expense->created_by = $request->user()->getKey();
        $expense->save();

        return OperatingExpenseResource::make($expense)
            ->response()
            ->setStatusCode(HttpStatus::HTTP_CREATED);
    }

    public function show(DriverProfile $profile, OperatingExpense $operatingExpense): OperatingExpenseResource
    {
        $this->authorize('view', $operatingExpense);

        return OperatingExpenseResource::make($operatingExpense);
    }

    public function update(
        SaveOperatingExpenseRequest $request,
        DriverProfile $profile,
        OperatingExpense $operatingExpense,
    ): OperatingExpenseResource {
        $this->authorize('update', $operatingExpense);

        $operatingExpense->fill($request->expenseAttributes());
        $operatingExpense->updated_by = $request->user()->getKey();
        $operatingExpense->save();

        return OperatingExpenseResource::make($operatingExpense);
    }

    public function destroy(Request $request, DriverProfile $profile, OperatingExpense $operatingExpense): Response
    {
        $this->authorize('delete', $operatingExpense);

        DB::transaction(function () use ($request, $operatingExpense): void {
            $operatingExpense->updated_by = $request->user()->getKey();
            $operatingExpense->save();
            $operatingExpense->delete();
        });

        return response()->noContent();
    }
}
