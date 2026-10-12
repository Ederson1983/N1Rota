<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Actions\CreateDebt;
use App\Domain\Finance\Models\Debt;
use App\Domain\Finance\Models\DebtInstallment;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Queries\DebtPortfolio;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Requests\Finance\RecordPaymentRequest;
use App\Http\Requests\Finance\SaveDebtRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpStatus;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Dívidas e parcelas (M07). */
final class DebtController extends Controller
{
    public function __construct(
        private readonly DebtPortfolio $portfolio,
        private readonly TenantContext $context,
    ) {}

    public function index(MonthPeriodRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('viewAny', [Debt::class, $profile]);

        $today = $this->today();
        $debts = Debt::query()
            ->where('profile_id', $profile->getKey())
            ->with('installments')
            ->orderBy('created_at')
            ->get();

        return response()->json([
            'data' => $debts->map(fn (Debt $debt): array => $this->present($debt, $today, withInstallments: true))->all(),
            'summary' => $this->portfolio->summary($profile, $request->period(), $today),
        ]);
    }

    public function store(SaveDebtRequest $request, DriverProfile $profile, CreateDebt $createDebt): JsonResponse
    {
        $this->authorize('create', [Debt::class, $profile]);

        $debt = $createDebt->handle($profile, $request->user(), $request->debtAttributes());

        return response()->json(['data' => $this->present($debt, $this->today(), withInstallments: true)], HttpStatus::HTTP_CREATED);
    }

    public function show(DriverProfile $profile, Debt $debt): JsonResponse
    {
        $this->authorize('view', $debt);

        return response()->json(['data' => $this->present($debt->load('installments'), $this->today(), withInstallments: true)]);
    }

    public function update(SaveDebtRequest $request, DriverProfile $profile, Debt $debt): JsonResponse
    {
        $this->authorize('update', $debt);

        $debt->fill($request->debtAttributes());
        $debt->updated_by = $request->user()->getKey();
        $debt->save();

        return response()->json(['data' => $this->present($debt->load('installments'), $this->today(), withInstallments: true)]);
    }

    public function destroy(Request $request, DriverProfile $profile, Debt $debt): Response
    {
        $this->authorize('delete', $debt);

        DB::transaction(function () use ($request, $debt): void {
            $debt->updated_by = $request->user()->getKey();
            $debt->save();
            $debt->delete();
        });

        return response()->noContent();
    }

    public function pay(RecordPaymentRequest $request, DriverProfile $profile, Debt $debt, int $number): JsonResponse
    {
        $this->authorize('update', $debt);

        $installment = $this->installment($debt, $number);
        $installment->paid_amount = $request->amountOr($installment->amount);
        $installment->paid_at = CarbonImmutable::parse($request->paidAt());
        $installment->save();

        return response()->json(['data' => $this->present($debt->load('installments'), $this->today(), withInstallments: true)]);
    }

    public function unpay(DriverProfile $profile, Debt $debt, int $number): JsonResponse
    {
        $this->authorize('update', $debt);

        $installment = $this->installment($debt, $number);
        $installment->paid_amount = null;
        $installment->paid_at = null;
        $installment->save();

        return response()->json(['data' => $this->present($debt->load('installments'), $this->today(), withInstallments: true)]);
    }

    private function installment(Debt $debt, int $number): DebtInstallment
    {
        return $debt->installments()->where('installment_number', $number)->first()
            ?? throw new NotFoundHttpException('Parcela inexistente.');
    }

    private function today(): CarbonImmutable
    {
        return $this->context->tenant()->today();
    }

    /** @return array<string, mixed> */
    private function present(Debt $debt, CarbonImmutable $today, bool $withInstallments = false): array
    {
        $data = [
            'id' => $debt->id,
            'profile_id' => $debt->profile_id,
            'description' => $debt->description,
            'creditor' => $debt->creditor,
            'total_amount' => $debt->total_amount,
            'installment_amount' => $debt->installment_amount,
            'installments_count' => $debt->installments_count,
            'first_due_date' => $debt->first_due_date->toDateString(),
            ...$this->portfolio->progress($debt, $today),
        ];

        if ($withInstallments) {
            $data['installments'] = $debt->installments->map(fn (DebtInstallment $item): array => [
                'number' => $item->installment_number,
                'due_date' => $item->due_date->toDateString(),
                'amount' => $item->amount,
                'paid_amount' => $item->paid_amount,
                'paid_at' => $item->paid_at?->toDateString(),
                'status' => $item->statusOn($today),
            ])->all();
        }

        return $data;
    }
}
