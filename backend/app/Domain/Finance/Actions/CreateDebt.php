<?php

namespace App\Domain\Finance\Actions;

use App\Domain\Finance\Models\Debt;
use App\Domain\Finance\Models\DebtInstallment;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Cadastra a dívida e gera as parcelas mensais a partir do 1º vencimento,
 * em uma única transação. Vencimento em dia 31 vira o último dia do mês.
 */
final class CreateDebt
{
    /** @param  array{description: string, creditor: string|null, total_amount: string, installment_amount: string, installments_count: int, first_due_date: string}  $data */
    public function handle(DriverProfile $profile, User $actor, array $data): Debt
    {
        return DB::transaction(function () use ($profile, $actor, $data): Debt {
            $debt = new Debt($data);
            $debt->profile_id = $profile->getKey();
            $debt->created_by = $actor->getKey();
            $debt->save();

            $firstDue = CarbonImmutable::parse($data['first_due_date']);

            for ($number = 1; $number <= $data['installments_count']; $number++) {
                $installment = new DebtInstallment([
                    'installment_number' => $number,
                    'due_date' => $firstDue->addMonthsNoOverflow($number - 1),
                    'amount' => $data['installment_amount'],
                ]);
                $installment->profile_id = $profile->getKey();
                $installment->debt_id = $debt->getKey();
                $installment->save();
            }

            return $debt->load('installments');
        });
    }
}
