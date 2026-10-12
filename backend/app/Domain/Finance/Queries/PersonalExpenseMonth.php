<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\PersonalExpense;
use App\Domain\Finance\Models\PersonalExpensePayment;
use App\Domain\Finance\Money;
use App\Domain\Finance\MonthPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Despesas pessoais aplicáveis a uma competência, com situação de pagamento:
 * previsto (total do mês), pago, pendente e vencido (vencimento < hoje).
 */
final class PersonalExpenseMonth
{
    /** @return Collection<int, array{expense: PersonalExpense, due_date: CarbonImmutable, payment: PersonalExpensePayment|null, status: string}> */
    public function items(DriverProfile $profile, MonthPeriod $period, CarbonImmutable $today): Collection
    {
        $expenses = PersonalExpense::query()
            ->where('profile_id', $profile->getKey())
            ->applicableTo($period)
            ->with(['payments' => fn ($query) => $query->where('competence', $period->start->toDateString())])
            ->orderBy('category')
            ->orderBy('due_day')
            ->get();

        return $expenses->map(function (PersonalExpense $expense) use ($period, $today): array {
            $payment = $expense->payments->first();
            $dueDate = $expense->dueDateIn($period);

            return [
                'expense' => $expense,
                'due_date' => $dueDate,
                'payment' => $payment,
                'status' => match (true) {
                    $payment !== null => 'paid',
                    $dueDate->lessThan($today) => 'overdue',
                    default => 'pending',
                },
            ];
        })->values();
    }

    /** Total previsto do mês (usado pela Régua do Dia como dado estruturado). */
    public function plannedTotal(DriverProfile $profile, MonthPeriod $period): ?string
    {
        $query = PersonalExpense::query()->where('profile_id', $profile->getKey())->applicableTo($period);

        return $query->exists() ? Money::normalize($query->sum('amount')) : null;
    }

    /**
     * @param  Collection<int, array{expense: PersonalExpense, status: string, payment: PersonalExpensePayment|null}>  $items
     * @return array<string, mixed>
     */
    public function summary(Collection $items): array
    {
        $sum = fn (Collection $rows): string => Decimal::round(
            Decimal::add('0', ...$rows->map(fn (array $row): string => $row['expense']->amount)->all()),
        );

        return [
            'planned_total' => $sum($items),
            'paid_total' => Decimal::round(Decimal::add('0', ...$items
                ->filter(fn (array $row): bool => $row['payment'] !== null)
                ->map(fn (array $row): string => $row['payment']->amount_paid)
                ->all())),
            'pending_total' => $sum($items->where('status', 'pending')),
            'overdue_total' => $sum($items->where('status', 'overdue')),
            'overdue_count' => $items->where('status', 'overdue')->count(),
            'by_category' => $items
                ->groupBy(fn (array $row): string => $row['expense']->category->value)
                ->map(fn (Collection $rows, string $category): array => [
                    'category' => $category,
                    'count' => $rows->count(),
                    'amount_total' => $sum($rows),
                ])
                ->values()
                ->all(),
        ];
    }
}
