<?php

namespace App\Domain\Finance\Queries;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\Models\Debt;
use App\Domain\Finance\Models\DebtInstallment;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Money;
use App\Domain\Finance\MonthPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Situação das dívidas de um perfil: progresso, saldo devedor e parcelas do
 * mês. A Régua considera apenas as parcelas que vencem na competência — nunca
 * o valor total da dívida (doc. mestre M07: sem contagem dupla).
 */
final class DebtPortfolio
{
    /** Parcelas com vencimento na competência (dado estruturado para a Régua). */
    public function monthInstallmentsTotal(DriverProfile $profile, MonthPeriod $period): ?string
    {
        if (! Debt::query()->where('profile_id', $profile->getKey())->exists()) {
            return null;
        }

        return Money::normalize($this->monthQuery($profile, $period)->sum('amount'));
    }

    /** @return array<string, mixed> */
    public function summary(DriverProfile $profile, MonthPeriod $period, CarbonImmutable $today): array
    {
        $month = $this->monthQuery($profile, $period)->get();
        $open = DebtInstallment::query()
            ->where('profile_id', $profile->getKey())
            ->whereNull('paid_at')
            ->whereHas('debt')
            ->get();
        $overdue = $open->filter(fn (DebtInstallment $installment): bool => $installment->due_date->lessThan($today));

        return [
            'month_due_total' => $this->total($month->pluck('amount')->all()),
            'month_paid_total' => $this->total($month->filter->isPaid()->pluck('paid_amount')->all()),
            'month_due_count' => $month->count(),
            'month_paid_count' => $month->filter->isPaid()->count(),
            'outstanding_balance' => $this->total($open->pluck('amount')->all()),
            'overdue_total' => $this->total($overdue->pluck('amount')->all()),
            'overdue_count' => $overdue->count(),
        ];
    }

    /** @return array<string, mixed> Progresso de uma dívida (parcelas já carregadas). */
    public function progress(Debt $debt, CarbonImmutable $today): array
    {
        $installments = $debt->installments;
        $paid = $installments->filter->isPaid();
        $open = $installments->reject->isPaid();

        return [
            'paid_count' => $paid->count(),
            'paid_total' => $this->total($paid->pluck('paid_amount')->all()),
            'remaining_count' => $open->count(),
            'remaining_balance' => $this->total($open->pluck('amount')->all()),
            'overdue_count' => $open->filter(fn (DebtInstallment $item): bool => $item->due_date->lessThan($today))->count(),
            'next_due_date' => $open->first()?->due_date->toDateString(),
            'progress_percent' => (int) floor($paid->count() * 100 / max(1, $installments->count())),
        ];
    }

    /** @return Builder<DebtInstallment> */
    private function monthQuery(DriverProfile $profile, MonthPeriod $period)
    {
        return DebtInstallment::query()
            ->where('profile_id', $profile->getKey())
            ->whereBetween('due_date', [$period->start->toDateString(), $period->end->toDateString()])
            ->whereHas('debt');
    }

    /** @param  list<string|null>  $values */
    private function total(array $values): string
    {
        return Decimal::round(Decimal::add('0', ...array_map(fn ($value): string => (string) $value, array_filter($values, fn ($value) => $value !== null))));
    }
}
