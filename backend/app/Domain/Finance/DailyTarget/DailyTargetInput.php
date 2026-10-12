<?php

namespace App\Domain\Finance\DailyTarget;

/**
 * Entradas da Régua do Dia para uma competência.
 *
 * Valores monetários são strings decimais. Os ganhos chegam separados pela
 * base declarada no lançamento: "net" (já recebido, inclui gorjetas) e
 * "gross" (antes da taxa da plataforma). A conversão é responsabilidade
 * exclusiva do calculador.
 */
final readonly class DailyTargetInput
{
    public function __construct(
        // Parâmetros mensais (financial_settings vigente)
        public string $desiredIncome,
        public bool $includePersonalExpenses,
        public string $personalExpenses,
        public string $debtInstallments,
        public string $operatingCosts,
        public string $taxes,
        public string $reservePercentage,
        public string $platformRate,
        public int $plannedWorkdays,
        // Realizado no mês (até ontem / hoje)
        public string $netReceivedBeforeToday,
        public string $grossAmountBeforeToday,
        public string $netReceivedToday,
        public string $grossAmountToday,
        public int $workedDaysBeforeToday,
        // Calendário: dias corridos restantes do mês contando hoje; 0 = mês encerrado
        public int $calendarDaysRemaining,
    ) {}
}
