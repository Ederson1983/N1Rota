<?php

namespace Tests\Unit\Finance;

use App\Domain\Finance\DailyTarget\DailyTargetCalculator;
use App\Domain\Finance\DailyTarget\DailyTargetInput;
use App\Domain\Finance\DailyTarget\DailyTargetStatus;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Homologação numérica da Régua do Dia contra os cenários da auditoria do
 * Rota Livre (docs/legacy-audit.md §6). Cada teste registra o resultado
 * original e o resultado da política regua-v1, com a justificativa da
 * divergência em docs/homologacao-regua-do-dia.md.
 */
final class DailyTargetCalculatorTest extends TestCase
{
    private DailyTargetCalculator $calculator;

    protected function setUp(): void
    {
        $this->calculator = new DailyTargetCalculator;
    }

    /**
     * Base comum C1 (carro próprio). Hoje = 02/10/2026; ganhos líquidos:
     * 01/10 250 + 10 de gorjeta; 02/10 300 e 50. Custos do veículo previstos
     * 1.450 (depreciação 600 + IPVA 100 + seguro 150 + combustível 600).
     */
    private function c1(array $overrides = []): DailyTargetInput
    {
        return new DailyTargetInput(...array_merge([
            'desiredIncome' => '3000',
            'includePersonalExpenses' => true,
            'personalExpenses' => '1500',
            'debtInstallments' => '500',
            'operatingCosts' => '1450',
            'taxes' => '75.90',
            'reservePercentage' => '10',
            'platformRate' => '22',
            'plannedWorkdays' => 22,
            'netReceivedBeforeToday' => '260',
            'grossAmountBeforeToday' => '0',
            'netReceivedToday' => '350',
            'grossAmountToday' => '0',
            'workedDaysBeforeToday' => 1,
            'calendarDaysRemaining' => 30,
        ], $overrides));
    }

    public function test_c1_monthly_need_matches_legacy_total(): void
    {
        $result = $this->calculator->calculate($this->c1());

        // Legado: conta = 6.825,90 e bruto = 8.751,15 — preservados.
        $this->assertSame('6825.90', $result->monthlyNeed);
        $this->assertSame('8751.15', $result->monthlyGrossEquivalent);
        $this->assertSame('300.00', $result->components['reserve']);
        $this->assertSame('1500.00', $result->components['personal_expenses']);
    }

    public function test_c1_daily_targets_separate_net_and_gross(): void
    {
        $result = $this->calculator->calculate($this->c1());

        // Legado exibia 397,78 como "meta diária" e a comparava com ganhos líquidos.
        // regua-v1: 397,78 é a meta em faturamento BRUTO; a meta líquida é 310,27.
        $this->assertSame('310.27', $result->baseDailyTarget);
        $this->assertSame('397.78', $result->baseDailyTargetGross);
    }

    public function test_c1_adjusted_target_does_not_reapply_platform_rate(): void
    {
        $result = $this->calculator->calculate($this->c1());

        // Legado: (8.751,15 − 610) / 20 = 407,06 e progresso 88% ("no caminho certo").
        // regua-v1: (6.825,90 − 260) / 21 = 312,66 e progresso 111% (meta do dia atingida).
        $this->assertSame('610.00', $result->receivedMonth);
        $this->assertSame('6215.90', $result->remainingMonth);
        $this->assertSame(21, $result->remainingPlannedDays);
        $this->assertSame('312.66', $result->adjustedDailyTarget);
        $this->assertSame('0.00', $result->remainingToday);
        $this->assertSame(111, $result->todayProgressPercent);
        $this->assertSame(DailyTargetStatus::MetToday, $result->status);
    }

    public function test_c2_renter_without_personal_expenses_or_debts(): void
    {
        // Legado: custo do veículo alugado = 900 × 4,33 + 40 × 30 = 5.097,00 (informado como previsão).
        $result = $this->calculator->calculate($this->c1([
            'includePersonalExpenses' => false,
            'debtInstallments' => '0',
            'operatingCosts' => '5097',
            'netReceivedBeforeToday' => '0',
            'netReceivedToday' => '0',
            'workedDaysBeforeToday' => 0,
        ]));

        // Legado: conta 8.472,90; bruto 10.862,69; meta diária (bruta) 493,76.
        $this->assertSame('8472.90', $result->monthlyNeed);
        $this->assertSame('10862.69', $result->monthlyGrossEquivalent);
        $this->assertNull($result->components['personal_expenses']);
        $this->assertSame('385.13', $result->baseDailyTarget);
        $this->assertSame('493.76', $result->baseDailyTargetGross);
        $this->assertSame('385.13', $result->adjustedDailyTarget);
        $this->assertSame(0, $result->todayProgressPercent);
        $this->assertSame(DailyTargetStatus::Behind, $result->status);
    }

    public function test_c3_last_planned_day_concentrates_the_remaining_need(): void
    {
        // Legado (D = 2, 2 dias com ganho): diasRest = max(1, 0) = 1; metaAjust 8.141,15.
        // regua-v1: hoje ainda é dia planejado (1 trabalhado antes) → Dr = 1; Ma = 6.565,90.
        $result = $this->calculator->calculate($this->c1(['plannedWorkdays' => 2]));

        $this->assertSame(1, $result->remainingPlannedDays);
        $this->assertSame('6565.90', $result->adjustedDailyTarget);
        $this->assertSame(5, $result->todayProgressPercent);
    }

    public function test_c3_without_remaining_planned_days_returns_specific_state(): void
    {
        // Legado dividiria por 1 (piso artificial). regua-v1 informa "sem dias restantes".
        $result = $this->calculator->calculate($this->c1(['plannedWorkdays' => 1]));

        $this->assertSame(DailyTargetStatus::NoDaysLeft, $result->status);
        $this->assertSame(0, $result->remainingPlannedDays);
        $this->assertNull($result->adjustedDailyTarget);
        $this->assertSame('6215.90', $result->remainingMonth);
    }

    public function test_c3_calendar_limits_remaining_planned_days(): void
    {
        // 22 dias planejados, mas restam só 3 dias no mês: Dr = 3.
        $result = $this->calculator->calculate($this->c1(['calendarDaysRemaining' => 3]));

        $this->assertSame(3, $result->remainingPlannedDays);
        $this->assertSame('2188.63', $result->adjustedDailyTarget);
    }

    public function test_c4_zero_values_are_respected_instead_of_legacy_defaults(): void
    {
        // Legado trocava 0 por 3000/22/10/22/75,90. regua-v1 respeita zero.
        $result = $this->calculator->calculate($this->c1([
            'reservePercentage' => '0',
            'platformRate' => '0',
            'taxes' => '0',
        ]));

        $this->assertSame('0.00', $result->components['reserve']);
        $this->assertSame('6450.00', $result->monthlyNeed);
        $this->assertNull($result->monthlyGrossEquivalent);
        $this->assertNull($result->baseDailyTargetGross);
    }

    public function test_c5_platform_rate_of_100_percent_is_rejected(): void
    {
        // Legado: conta / (1 − 1) = ∞, exibido como "R$ ∞".
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate($this->c1(['platformRate' => '100']));
    }

    public function test_gross_entries_are_converted_to_net_with_the_platform_rate(): void
    {
        // 100 bruto com taxa de 20% = 80 recebidos; somado a 50 líquidos.
        $result = $this->calculator->calculate($this->c1([
            'platformRate' => '20',
            'netReceivedBeforeToday' => '50',
            'grossAmountBeforeToday' => '100',
            'netReceivedToday' => '0',
        ]));

        $this->assertSame('130.00', $result->receivedBeforeToday);
        $this->assertSame('80.00', $result->grossConvertedMonth);
    }

    public function test_goal_reached_when_month_need_is_covered(): void
    {
        $result = $this->calculator->calculate($this->c1([
            'netReceivedBeforeToday' => '7000',
            'netReceivedToday' => '0',
        ]));

        $this->assertSame(DailyTargetStatus::GoalReached, $result->status);
        $this->assertSame('0.00', $result->remainingMonth);
        $this->assertNull($result->adjustedDailyTarget);
    }

    public function test_past_month_is_closed_with_final_balance(): void
    {
        $result = $this->calculator->calculate($this->c1(['calendarDaysRemaining' => 0]));

        $this->assertSame(DailyTargetStatus::MonthClosed, $result->status);
        $this->assertNull($result->adjustedDailyTarget);
        $this->assertSame('6215.90', $result->remainingMonth);
    }

    public function test_rounding_is_half_up_to_cents(): void
    {
        $result = $this->calculator->calculate(new DailyTargetInput(
            desiredIncome: '100',
            includePersonalExpenses: false,
            personalExpenses: '0',
            debtInstallments: '0',
            operatingCosts: '0',
            taxes: '0',
            reservePercentage: '0',
            platformRate: '0',
            plannedWorkdays: 3,
            netReceivedBeforeToday: '0',
            grossAmountBeforeToday: '0',
            netReceivedToday: '0',
            grossAmountToday: '0',
            workedDaysBeforeToday: 0,
            calendarDaysRemaining: 3,
        ));

        $this->assertSame('33.33', $result->baseDailyTarget);
    }

    public function test_planned_workdays_must_be_positive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->calculator->calculate($this->c1(['plannedWorkdays' => 0]));
    }
}
