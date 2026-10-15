<?php

namespace App\Domain\Finance\Reports;

use App\Domain\Finance\Enums\OperatingExpenseCategory;
use App\Domain\Finance\Enums\Platform;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\MonthPeriod;
use Carbon\CarbonImmutable;

/**
 * Prepara o relatório mensal para o PDF: textos e valores já formatados em
 * pt-BR, a partir dos mesmos dados da tela e do CSV (MonthlyReport).
 */
final class MonthlyReportDocument
{
    private const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    private const COMPARISON_LABELS = [
        'received_net' => 'Recebido',
        'work_costs_total' => 'Custos do trabalho',
        'operating_result' => 'Resultado operacional',
        'final_balance' => 'Saldo final',
    ];

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function build(array $report, DriverProfile $profile, MonthPeriod $period, string $ownerName, CarbonImmutable $issuedAt): array
    {
        $results = $report['results'];
        $totals = $report['totals'];

        return [
            'title' => 'Relatório mensal — '.self::monthLabel($period->month()),
            'ownerName' => $ownerName,
            'profileLabel' => $profile->profile_type->label(),
            'periodLabel' => self::monthLabel($period->month()),
            'periodRange' => $period->start->format('d/m/Y').' a '.$period->end->format('d/m/Y'),
            'issuedAt' => $issuedAt->format('d/m/Y \à\s H:i'),
            'kpis' => [
                ['Recebido', self::money($results['received_net']), 'pos'],
                ['Custos do trabalho', self::money($results['work_costs_total']), 'neg'],
                ['Resultado operacional', self::money($results['operating_result']), self::tone($results['operating_result'])],
                ['Saldo final', self::money($results['final_balance']), self::tone($results['final_balance'])],
            ],
            'balance' => [
                ['Recebido (líquido)', self::money($results['received_net'])],
                ['Custos operacionais', '− '.self::money($report['costs']['amount_total'])],
                ['Manutenção', '− '.self::money($report['vehicle']['maintenance_total'])],
                ['Aluguel pago', '− '.self::money($report['vehicle']['rental_paid_total'])],
                ['Despesas pessoais previstas', '− '.self::money($report['personal_expenses']['planned_total'])],
                ['Parcelas de dívidas do mês', '− '.self::money($report['debts']['month_due_total'])],
            ],
            'finalBalance' => self::money($results['final_balance']),
            'performance' => [
                ['Corridas', number_format((int) $totals['rides_count'], 0, ',', '.')],
                ['Km rodados', self::number($totals['distance_km'], 1).' km'],
                ['Tempo trabalhado', self::duration((int) $totals['worked_minutes'])],
                ['Dias trabalhados', (string) $totals['worked_days']],
                ['Gorjetas', self::money($totals['tips_total'])],
                ['Média por corrida', self::optionalMoney($report['kpis']['received_per_ride'])],
                ['Recebido por hora', self::optionalMoney($report['kpis']['received_per_hour'])],
                ['Recebido por km', self::optionalMoney($report['kpis']['received_per_km'])],
                ['Resultado por hora', self::optionalMoney($report['kpis']['result_per_hour'])],
            ],
            'platforms' => array_map(fn (array $row): array => [
                Platform::from($row['platform'])->label(),
                self::money($row['received_total']),
            ], $report['by_platform']),
            'categories' => array_map(fn (array $row): array => [
                OperatingExpenseCategory::from($row['category'])->label(),
                self::money($row['amount_total']),
            ], $report['costs']['by_category']),
            'commitments' => array_values(array_filter([
                ['Despesas pessoais pagas', self::money($report['personal_expenses']['paid_total'])],
                ['Parcelas pagas no mês', self::money($report['debts']['month_paid_total'])],
                ['Saldo devedor total', self::money($report['debts']['outstanding_balance'])],
                $report['mei'] !== null ? ['DAS do MEI no mês', self::money($report['mei']['das_amount'])] : null,
            ])),
            'previousLabel' => self::monthLabel($report['comparison']['previous_month']),
            'comparison' => array_map(fn (array $row): array => [
                self::COMPARISON_LABELS[$row['metric']],
                self::money($row['current']),
                self::money($row['previous']),
                ($row['difference'][0] === '-' ? '−' : '+').' '.self::money(ltrim($row['difference'], '-'))
                    .($row['percent'] !== null ? ' ('.self::number($row['percent'], 1).'%)' : ''),
            ], $report['comparison']['metrics']),
            'notes' => $this->notes($results),
        ];
    }

    /** @return list<string> */
    private function notes(array $results): array
    {
        $notes = [
            'Valores calculados a partir dos lançamentos registrados por você no N1Rota; não substituem a contabilidade nem extratos oficiais.',
            'O saldo final desconta as despesas pessoais previstas e as parcelas de dívidas do mês, pagas ou não.',
            'Indicadores por corrida, hora e km aparecem como "—" quando não há dados suficientes.',
        ];

        if (! $results['platform_rate_configured'] && (float) $results['unconverted_gross_amount'] > 0) {
            $notes[] = 'Há '.self::money($results['unconverted_gross_amount']).' informados como valor bruto sem taxa da plataforma configurada; esse valor não entrou no recebido líquido.';
        }

        return $notes;
    }

    public static function monthLabel(string $month): string
    {
        [$year, $number] = explode('-', $month);

        return ucfirst(self::MONTHS[(int) $number - 1]).' de '.$year;
    }

    public static function money(string|int|float|null $value): string
    {
        $value = (string) ($value ?? 0);

        return str_starts_with($value, '-') ? '−R$ '.self::number(substr($value, 1), 2) : 'R$ '.self::number($value, 2);
    }

    private static function optionalMoney(?string $value): string
    {
        return $value === null ? '—' : self::money($value);
    }

    private static function number(string|int|float $value, int $decimals): string
    {
        return number_format((float) $value, $decimals, ',', '.');
    }

    private static function duration(int $minutes): string
    {
        return intdiv($minutes, 60).'h'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    private static function tone(string $value): string
    {
        return $value !== '' && $value[0] === '-' ? 'neg' : 'pos';
    }
}
