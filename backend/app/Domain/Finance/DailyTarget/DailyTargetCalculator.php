<?php

namespace App\Domain\Finance\DailyTarget;

use App\Domain\Finance\Decimal;
use App\Domain\Finance\PlatformFee;
use InvalidArgumentException;

/**
 * Régua do Dia (M03) — política "regua-v1", homologada (REG-D1, REG-D2, REG-D3).
 *
 * Base de cálculo: valor LÍQUIDO (o que efetivamente cai na conta).
 *
 *   N   = renda desejada + despesas pessoais (se incluídas) + parcelas
 *         + custos operacionais previstos + tributos + reserva
 *   reserva = renda desejada × reserva%                       (premissa do Rota Livre)
 *   B   = N / (1 − taxa)        faturamento bruto equivalente (apenas informativo)
 *   Md  = N / D                 meta diária base, D = dias planejados no mês
 *   Fh  = recebido líquido até ontem (lançamentos brutos × (1 − taxa))
 *   Dr  = min(D − dias trabalhados até ontem, dias corridos restantes contando hoje)
 *   Ma  = max(0, N − Fh) / Dr   meta ajustada para hoje
 *
 * Divergências intencionais em relação ao Rota Livre (docs/homologacao-regua-do-dia.md):
 * a taxa não é reaplicada sobre valores líquidos; Dr = 0 gera estado próprio
 * em vez de dividir por 1; hoje conta como dia restante.
 */
final class DailyTargetCalculator
{
    public const POLICY_VERSION = 'regua-v1';

    /** Decisões homologadas: REG-D1 (hoje conta como dia restante), REG-D2, REG-D3. */

    /** Limiar "no caminho certo" herdado do Rota Livre (pct ≥ 70). */
    public const ON_TRACK_PERCENT = 70;

    public const MET_PERCENT = 100;

    private const MAX_PERCENT = 100;

    public function calculate(DailyTargetInput $input): DailyTargetResult
    {
        $this->assertValid($input);

        $reserve = Decimal::mul($input->desiredIncome, Decimal::percentage($input->reservePercentage));
        $personalExpenses = $input->includePersonalExpenses ? $input->personalExpenses : null;

        $need = Decimal::add(
            $input->desiredIncome,
            $personalExpenses ?? '0',
            $input->debtInstallments,
            $input->operatingCosts,
            $input->taxes,
            $reserve,
        );

        $grossEquivalent = Decimal::isZero($input->platformRate)
            ? null
            : PlatformFee::grossOf($need, $input->platformRate);
        $baseDaily = Decimal::div($need, (string) $input->plannedWorkdays);

        $grossConvertedBefore = PlatformFee::netOf($input->grossAmountBeforeToday, $input->platformRate);
        $grossConvertedToday = PlatformFee::netOf($input->grossAmountToday, $input->platformRate);
        $receivedBefore = Decimal::add($input->netReceivedBeforeToday, $grossConvertedBefore);
        $receivedToday = Decimal::add($input->netReceivedToday, $grossConvertedToday);
        $receivedMonth = Decimal::add($receivedBefore, $receivedToday);

        $remainingMonth = Decimal::maxZero(Decimal::sub($need, $receivedMonth));
        $remainingForToday = Decimal::maxZero(Decimal::sub($need, $receivedBefore));
        $remainingPlannedDays = min(
            max(0, $input->plannedWorkdays - $input->workedDaysBeforeToday),
            $input->calendarDaysRemaining,
        );

        $adjusted = null;
        $remainingToday = null;
        $progress = null;

        if ($input->calendarDaysRemaining === 0) {
            $status = Decimal::isZero($remainingMonth) ? DailyTargetStatus::GoalReached : DailyTargetStatus::MonthClosed;
        } elseif (Decimal::isZero($remainingForToday)) {
            $status = DailyTargetStatus::GoalReached;
        } elseif ($remainingPlannedDays === 0) {
            $status = DailyTargetStatus::NoDaysLeft;
        } else {
            $adjusted = Decimal::div($remainingForToday, (string) $remainingPlannedDays);
            $remainingToday = Decimal::maxZero(Decimal::sub($adjusted, $receivedToday));
            $progress = $this->percent($receivedToday, $adjusted);
            $status = match (true) {
                $progress >= self::MET_PERCENT => DailyTargetStatus::MetToday,
                $progress >= self::ON_TRACK_PERCENT => DailyTargetStatus::OnTrack,
                default => DailyTargetStatus::Behind,
            };
        }

        return new DailyTargetResult(
            policyVersion: self::POLICY_VERSION,
            status: $status,
            components: [
                'desired_income' => Decimal::round($input->desiredIncome),
                'personal_expenses' => $personalExpenses === null ? null : Decimal::round($personalExpenses),
                'debt_installments' => Decimal::round($input->debtInstallments),
                'operating_costs' => Decimal::round($input->operatingCosts),
                'taxes' => Decimal::round($input->taxes),
                'reserve' => Decimal::round($reserve),
            ],
            monthlyNeed: Decimal::round($need),
            monthlyGrossEquivalent: $grossEquivalent === null ? null : Decimal::round($grossEquivalent),
            baseDailyTarget: Decimal::round($baseDaily),
            baseDailyTargetGross: $grossEquivalent === null
                ? null
                : Decimal::round(Decimal::div($grossEquivalent, (string) $input->plannedWorkdays)),
            receivedMonth: Decimal::round($receivedMonth),
            receivedBeforeToday: Decimal::round($receivedBefore),
            receivedToday: Decimal::round($receivedToday),
            grossConvertedMonth: Decimal::round(Decimal::add($grossConvertedBefore, $grossConvertedToday)),
            remainingMonth: Decimal::round($remainingMonth),
            plannedWorkdays: $input->plannedWorkdays,
            workedDaysBeforeToday: $input->workedDaysBeforeToday,
            remainingPlannedDays: $remainingPlannedDays,
            adjustedDailyTarget: $adjusted === null ? null : Decimal::round($adjusted),
            remainingToday: $remainingToday === null ? null : Decimal::round($remainingToday),
            todayProgressPercent: $progress,
        );
    }

    /** Percentual inteiro (piso), sem teto: 150% é informação útil. */
    private function percent(string $value, string $target): int
    {
        if (Decimal::isZero($target)) {
            return self::MAX_PERCENT;
        }

        return (int) bcmul(Decimal::div($value, $target), '100', 0);
    }

    private function assertValid(DailyTargetInput $input): void
    {
        if ($input->plannedWorkdays < 1) {
            throw new InvalidArgumentException('Dias planejados devem ser ao menos 1.');
        }

        if (Decimal::compare($input->platformRate, '0') < 0 || Decimal::compare($input->platformRate, '100') >= 0) {
            throw new InvalidArgumentException('Taxa da plataforma deve estar entre 0 e 100 (exclusivo).');
        }

        if (Decimal::compare($input->reservePercentage, '0') < 0 || Decimal::compare($input->reservePercentage, '100') > 0) {
            throw new InvalidArgumentException('Reserva deve estar entre 0% e 100%.');
        }
    }
}
