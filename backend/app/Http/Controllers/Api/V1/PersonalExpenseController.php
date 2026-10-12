<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Enums\PersonalExpenseCategory;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\PersonalExpense;
use App\Domain\Finance\Models\PersonalExpensePayment;
use App\Domain\Finance\MonthPeriod;
use App\Domain\Finance\Queries\PersonalExpenseMonth;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use App\Http\Requests\Finance\RecordPaymentRequest;
use App\Http\Requests\Finance\SavePersonalExpenseRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response as HttpStatus;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Despesas pessoais (M06): cadastro, visão mensal com vencimentos e
 * pagamentos por competência.
 */
final class PersonalExpenseController extends Controller
{
    public function __construct(
        private readonly PersonalExpenseMonth $month,
        private readonly TenantContext $context,
    ) {}

    public function index(MonthPeriodRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('viewAny', [PersonalExpense::class, $profile]);

        $period = $request->period();
        $items = $this->month->items($profile, $period, $this->context->tenant()->today());

        return response()->json([
            'data' => $items->map(fn (array $item): array => $this->present($item))->all(),
            'period' => ['month' => $period->month()],
            'summary' => $this->month->summary($items),
            // Catálogo do Rota Livre (fonte única para o formulário do frontend).
            'catalog' => collect(PersonalExpenseCategory::cases())
                ->mapWithKeys(fn (PersonalExpenseCategory $category): array => [$category->value => $category->subcategories()])
                ->all(),
        ]);
    }

    public function store(SavePersonalExpenseRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('create', [PersonalExpense::class, $profile]);

        $expense = new PersonalExpense($request->expenseAttributes());
        $expense->profile_id = $profile->getKey();
        $expense->created_by = $request->user()->getKey();
        $expense->save();

        return response()->json(['data' => $this->presentExpense($expense)], HttpStatus::HTTP_CREATED);
    }

    public function update(SavePersonalExpenseRequest $request, DriverProfile $profile, PersonalExpense $personalExpense): JsonResponse
    {
        $this->authorize('update', $personalExpense);

        $personalExpense->fill($request->expenseAttributes());
        $personalExpense->updated_by = $request->user()->getKey();
        $personalExpense->save();

        return response()->json(['data' => $this->presentExpense($personalExpense)]);
    }

    public function destroy(Request $request, DriverProfile $profile, PersonalExpense $personalExpense): Response
    {
        $this->authorize('delete', $personalExpense);

        DB::transaction(function () use ($request, $personalExpense): void {
            $personalExpense->updated_by = $request->user()->getKey();
            $personalExpense->save();
            $personalExpense->delete();
        });

        return response()->noContent();
    }

    /** Marca a despesa como paga na competência informada (padrão: mês corrente). */
    public function pay(RecordPaymentRequest $request, DriverProfile $profile, PersonalExpense $personalExpense): JsonResponse
    {
        $this->authorize('update', $personalExpense);

        $period = $this->competence($request);
        $this->assertApplicable($personalExpense, $period);

        $payment = PersonalExpensePayment::query()
            ->where('expense_id', $personalExpense->getKey())
            ->where('competence', $period->start->toDateString())
            ->first() ?? new PersonalExpensePayment(['competence' => $period->start->toDateString()]);
        $payment->fill([
            'amount_paid' => $request->amountOr($personalExpense->amount),
            'paid_at' => $request->paidAt(),
        ]);
        if (! $payment->exists) {
            $payment->expense_id = $personalExpense->getKey();
            $payment->created_by = $request->user()->getKey();
        }
        $payment->save();

        return response()->json(['data' => [
            'competence' => $period->month(),
            'amount_paid' => $payment->amount_paid,
            'paid_at' => $payment->paid_at->toDateString(),
        ]]);
    }

    public function unpay(RecordPaymentRequest $request, DriverProfile $profile, PersonalExpense $personalExpense): Response
    {
        $this->authorize('update', $personalExpense);

        PersonalExpensePayment::query()
            ->where('expense_id', $personalExpense->getKey())
            ->where('competence', $this->competence($request)->start->toDateString())
            ->delete();

        return response()->noContent();
    }

    private function competence(RecordPaymentRequest $request): MonthPeriod
    {
        $month = $request->validated('month');

        return $month === null
            ? MonthPeriod::containing($this->context->tenant()->today())
            : MonthPeriod::fromString($month);
    }

    private function assertApplicable(PersonalExpense $expense, MonthPeriod $period): void
    {
        $applicable = PersonalExpense::query()->whereKey($expense->getKey())->applicableTo($period)->exists();

        if (! $applicable) {
            throw new ConflictHttpException('A despesa não vale para esta competência.');
        }
    }

    /** @param  array{expense: PersonalExpense, due_date: CarbonImmutable, payment: PersonalExpensePayment|null, status: string}  $item */
    private function present(array $item): array
    {
        return [
            ...$this->presentExpense($item['expense']),
            'due_date' => $item['due_date']->toDateString(),
            'status' => $item['status'],
            'payment' => $item['payment'] === null ? null : [
                'amount_paid' => $item['payment']->amount_paid,
                'paid_at' => $item['payment']->paid_at->toDateString(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function presentExpense(PersonalExpense $expense): array
    {
        return [
            'id' => $expense->id,
            'profile_id' => $expense->profile_id,
            'category' => $expense->category->value,
            'subcategory' => $expense->subcategory,
            'description' => $expense->description,
            'amount' => $expense->amount,
            'expense_type' => $expense->expense_type->value,
            'is_recurring' => $expense->is_recurring,
            'due_day' => $expense->due_day,
            'start_month' => $expense->start_month->format('Y-m'),
            'end_month' => $expense->end_month?->format('Y-m'),
        ];
    }
}
