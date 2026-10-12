<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Finance\Queries\MonthlyReport;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Finance\MonthPeriodRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Relatórios (M12): mensal em JSON e exportação CSV. */
final class ReportController extends Controller
{
    public function __construct(
        private readonly MonthlyReport $report,
        private readonly TenantContext $context,
    ) {}

    public function monthly(MonthPeriodRequest $request, DriverProfile $profile): JsonResponse
    {
        $this->authorize('viewAny', [Earning::class, $profile]);

        $period = $request->period();

        return response()->json(['data' => $this->report->forProfile($profile, $period, $this->context->tenant()->today())]);
    }

    public function monthlyCsv(MonthPeriodRequest $request, DriverProfile $profile): StreamedResponse
    {
        $this->authorize('viewAny', [Earning::class, $profile]);

        $period = $request->period();
        $data = $this->report->forProfile($profile, $period, $this->context->tenant()->today());
        $rows = $this->rows($data);

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            // BOM para o Excel reconhecer UTF-8; separador ";" (padrão pt-BR).
            fwrite($output, "\xEF\xBB\xBF");
            fputcsv($output, ['Seção', 'Indicador', 'Valor'], ';');
            foreach ($rows as $row) {
                fputcsv($output, $row, ';');
            }
            fclose($output);
        }, "n1rota-relatorio-{$period->month()}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return list<array{string, string, string}> */
    private function rows(array $data): array
    {
        $money = fn (?string $value): string => $value === null ? '' : str_replace('.', ',', $value);
        $results = $data['results'];

        $rows = [
            ['Competência', 'Mês', $data['period']['month']],
            ['Ganhos', 'Recebido líquido', $money($results['received_net'])],
            ['Ganhos', 'Gorjetas', $money($data['totals']['tips_total'])],
            ['Ganhos', 'Corridas', (string) $data['totals']['rides_count']],
            ['Ganhos', 'Km rodados', $money($data['totals']['distance_km'])],
            ['Ganhos', 'Minutos trabalhados', (string) $data['totals']['worked_minutes']],
            ['Ganhos', 'Dias trabalhados', (string) $data['totals']['worked_days']],
        ];

        foreach ($data['by_platform'] as $platform) {
            $rows[] = ['Ganhos por plataforma', $platform['platform'], $money($platform['received_total'])];
        }

        $rows[] = ['Custos', 'Custos operacionais', $money($data['costs']['amount_total'])];
        foreach ($data['costs']['by_category'] as $category) {
            $rows[] = ['Custos por categoria', $category['category'], $money($category['amount_total'])];
        }

        array_push(
            $rows,
            ['Custos', 'Manutenção', $money($data['vehicle']['maintenance_total'])],
            ['Custos', 'Aluguel pago', $money($data['vehicle']['rental_paid_total'])],
            ['Despesas pessoais', 'Previstas', $money($data['personal_expenses']['planned_total'])],
            ['Despesas pessoais', 'Pagas', $money($data['personal_expenses']['paid_total'])],
            ['Dívidas', 'Parcelas do mês', $money($data['debts']['month_due_total'])],
            ['Dívidas', 'Parcelas pagas', $money($data['debts']['month_paid_total'])],
            ['Dívidas', 'Saldo devedor', $money($data['debts']['outstanding_balance'])],
            ['Resultado', 'Resultado operacional', $money($results['operating_result'])],
            ['Resultado', 'Saldo final', $money($results['final_balance'])],
        );

        foreach ($data['kpis'] as $kpi => $value) {
            $rows[] = ['Indicadores', $kpi, $money($value)];
        }

        return $rows;
    }
}
