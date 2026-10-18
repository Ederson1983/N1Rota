<?php

namespace App\Domain\Privacy;

use App\Domain\Finance\Reports\MonthlyReportDocument;
use Carbon\CarbonImmutable;

/**
 * Cópia legível dos dados do titular (LGPD art. 18, II): transforma a
 * exportação completa (PersonalDataExport) em seções com nomes e valores em
 * português, sem identificadores técnicos. Tabelas novas aparecem com o
 * nome técnico até ganharem um rótulo aqui — nada fica de fora da cópia.
 */
final class PersonalDataDocument
{
    /** Colunas internas que não dizem nada ao titular. */
    private const HIDDEN = ['id', 'tenant_id', 'profile_id', 'debt_id', 'expense_id', 'subscription_id', 'plan_id', 'payment_event_id',
        'created_by', 'updated_by', 'provider_subscription_ref', 'provider_reference', 'last_provider_event_at', 'monthly_amount', 'deleted_at'];

    /** @var array<string, array{0: string, 1: array<string, string>}> */
    private const SECTIONS = [
        'finance.driver_profiles' => ['Perfis de veículo', ['profile_type' => 'Perfil', 'status' => 'Situação', 'created_at' => 'Criado em']],
        'finance.earnings' => ['Ganhos', ['work_date' => 'Data', 'platform' => 'Plataforma', 'shift' => 'Turno', 'amount' => 'Valor', 'amount_basis' => 'Base', 'tips' => 'Gorjetas', 'rides_count' => 'Corridas', 'distance_km' => 'Km', 'worked_minutes' => 'Minutos']],
        'finance.operating_expenses' => ['Custos operacionais', ['expense_date' => 'Data', 'category' => 'Categoria', 'description' => 'Descrição', 'amount' => 'Valor', 'fuel_liters' => 'Litros', 'insurance_period' => 'Periodicidade do seguro', 'installment_number' => 'Parcela', 'installments_count' => 'Total de parcelas']],
        'finance.personal_expenses' => ['Despesas pessoais', ['category' => 'Categoria', 'subcategory' => 'Subcategoria', 'description' => 'Descrição', 'amount' => 'Valor', 'expense_type' => 'Tipo', 'is_recurring' => 'Recorrente', 'due_day' => 'Vencimento', 'start_month' => 'Início', 'end_month' => 'Fim']],
        'finance.personal_expense_payments' => ['Pagamentos de despesas pessoais', ['competence' => 'Competência', 'amount_paid' => 'Valor pago', 'paid_at' => 'Pago em']],
        'finance.debts' => ['Dívidas', ['description' => 'Descrição', 'creditor' => 'Credor', 'total_amount' => 'Valor total', 'installment_amount' => 'Parcela', 'installments_count' => 'Parcelas', 'first_due_date' => 'Primeiro vencimento']],
        'finance.debt_installments' => ['Parcelas de dívidas', ['installment_number' => 'Parcela', 'due_date' => 'Vencimento', 'amount' => 'Valor', 'paid_amount' => 'Valor pago', 'paid_at' => 'Pago em']],
        'finance.financial_settings' => ['Parâmetros da Meta do Dia', ['effective_from' => 'Vigência', 'desired_income' => 'Renda desejada', 'operating_costs_monthly' => 'Custos mensais', 'taxes_monthly' => 'Impostos mensais', 'reserve_percentage' => 'Reserva (%)', 'platform_rate' => 'Taxa da plataforma (%)', 'planned_workdays' => 'Dias planejados']],
        'finance.financial_goals' => ['Metas', ['effective_from' => 'Vigência', 'monthly_received' => 'Recebido no mês', 'monthly_operating_result' => 'Resultado no mês', 'monthly_distance_km' => 'Km no mês', 'monthly_rides' => 'Corridas no mês', 'monthly_savings' => 'Economia no mês', 'weekly_received' => 'Recebido na semana', 'daily_received' => 'Recebido no dia']],
        'finance.mei_records' => ['MEI', ['competence' => 'Competência', 'gross_revenue' => 'Faturamento', 'das_amount' => 'DAS', 'das_paid_at' => 'DAS pago em', 'platform_withholding' => 'Retenção das plataformas']],
        'finance.mei_annual_limits' => ['Limite anual do MEI', ['year' => 'Ano', 'annual_limit' => 'Limite informado']],
        'vehicle.vehicles' => ['Veículo', ['display_name' => 'Veículo', 'model_year' => 'Ano', 'acquisition_value' => 'Valor de aquisição', 'residual_value' => 'Valor residual', 'depreciation_km' => 'Km para depreciação', 'current_odometer_km' => 'Odômetro', 'monthly_km' => 'Km por mês', 'ipva_monthly' => 'IPVA mensal', 'insurance_monthly' => 'Seguro mensal', 'financing_monthly' => 'Financiamento mensal', 'fuel_monthly' => 'Combustível mensal']],
        'vehicle.maintenance_records' => ['Manutenções', ['service_date' => 'Data', 'service_type' => 'Serviço', 'description' => 'Descrição', 'odometer_km' => 'Odômetro', 'cost' => 'Valor', 'next_service_km' => 'Próxima (km)', 'workshop' => 'Oficina']],
        'vehicle.rental_settings' => ['Aluguel do veículo', ['effective_from' => 'Vigência', 'weekly_amount' => 'Valor semanal', 'workdays_per_week' => 'Dias por semana', 'daily_fuel_estimate' => 'Combustível por dia', 'other_monthly_costs' => 'Outros custos mensais']],
        'vehicle.rental_payments' => ['Pagamentos de aluguel', ['period_start' => 'Início', 'period_end' => 'Fim', 'amount' => 'Valor', 'workdays' => 'Dias trabalhados', 'paid_at' => 'Pago em']],
        'billing.subscriptions' => ['Assinatura', ['status' => 'Situação', 'price_amount' => 'Valor contratado', 'billing_interval' => 'Periodicidade', 'current_period_start' => 'Início do período', 'current_period_end' => 'Fim do período', 'cancel_at' => 'Cancelamento agendado para', 'canceled_at' => 'Cancelada em', 'created_at' => 'Contratada em']],
        'billing.subscription_events' => ['Histórico da assinatura', ['occurred_at' => 'Data', 'from_status' => 'De', 'to_status' => 'Para', 'reason' => 'Motivo']],
        'billing.payment_transactions' => ['Pagamentos da assinatura', ['occurred_at' => 'Data', 'amount' => 'Valor', 'status' => 'Situação', 'failure_reason' => 'Motivo da recusa', 'is_simulated' => 'Simulado']],
    ];

    /** Valores codificados → texto. */
    private const VALUES = [
        'platform' => ['uber' => 'Uber', 'ninety_nine' => '99', 'indrive' => 'InDrive', 'private' => 'Particular'],
        'shift' => ['morning' => 'Manhã', 'afternoon' => 'Tarde', 'night' => 'Noite', 'dawn' => 'Madrugada', 'full_day' => 'Dia todo'],
        'amount_basis' => ['net' => 'Líquido', 'gross' => 'Bruto'],
        'profile_type' => ['owner' => 'Carro próprio', 'renter' => 'Carro alugado'],
        'service_type' => ['general_review' => 'Revisão geral', 'oil_change' => 'Troca de óleo', 'tires' => 'Pneus', 'brakes' => 'Freios', 'suspension' => 'Suspensão', 'electrical' => 'Elétrica', 'bodywork' => 'Funilaria', 'other' => 'Outros'],
        'category' => ['fuel' => 'Combustível', 'car_wash' => 'Lavagem', 'toll' => 'Pedágio', 'parking' => 'Estacionamento', 'fine' => 'Multa', 'vehicle_insurance' => 'Seguro do Veículo',
            'housing' => 'Moradia', 'utilities' => 'Utilidades', 'food' => 'Alimentação', 'health' => 'Saúde', 'education' => 'Educação', 'leisure' => 'Lazer', 'personal_transport' => 'Transporte pessoal', 'other' => 'Outros'],
        'status' => ['active' => 'Ativa', 'pending' => 'Aguardando pagamento', 'past_due' => 'Pagamento pendente', 'suspended' => 'Suspensa', 'canceled' => 'Cancelada', 'expired' => 'Encerrada',
            'succeeded' => 'Aprovado', 'failed' => 'Recusado', 'refunded' => 'Estornado', 'archived' => 'Arquivado'],
        'billing_interval' => ['month' => 'Mensal', 'year' => 'Anual'],
        'expense_type' => ['fixed' => 'Fixa', 'variable' => 'Variável'],
        'insurance_period' => ['monthly' => 'Mensal', 'annual' => 'Anual'],
    ];

    private const MONEY = ['amount', 'annual_limit', 'tips', 'total_amount', 'installment_amount', 'paid_amount', 'amount_paid', 'desired_income', 'operating_costs_monthly',
        'taxes_monthly', 'monthly_received', 'monthly_operating_result', 'monthly_savings', 'weekly_received', 'daily_received', 'gross_revenue', 'das_amount',
        'platform_withholding', 'acquisition_value', 'residual_value', 'ipva_monthly', 'insurance_monthly', 'financing_monthly', 'fuel_monthly', 'cost',
        'weekly_amount', 'daily_fuel_estimate', 'other_monthly_costs', 'price_amount'];

    /**
     * @param  array<string, mixed>  $export
     * @return array<string, mixed>
     */
    public function build(array $export, CarbonImmutable $issuedAt, string $timezone): array
    {
        $account = (array) $export['account'];
        $sections = [];

        foreach ($export['data'] as $table => $rows) {
            [$title, $columns] = self::SECTIONS[$table] ?? [$table, []];
            $rows = array_map(fn ($row): array => (array) $row, $rows);
            if ($columns === [] && $rows !== []) {
                $columns = array_combine($keys = array_values(array_diff(array_keys($rows[0]), self::HIDDEN)), $keys);
            }

            $sections[] = [
                'title' => $title,
                'headers' => array_values($columns),
                'rows' => array_map(fn (array $row): array => array_map(
                    fn (string $column): string => $this->format($column, $row[$column] ?? null, $timezone),
                    array_keys($columns),
                ), $rows),
            ];
        }

        return [
            'title' => 'Cópia dos meus dados',
            'issuedAt' => $issuedAt->setTimezone($timezone)->format('d/m/Y \à\s H:i'),
            'account' => [
                ['Nome', (string) ($account['name'] ?? '')],
                ['E-mail', (string) ($account['email'] ?? '')],
                ['Telefone/WhatsApp', (string) ($account['phone'] ?? '') ?: 'Não informado'],
                ['Conta criada em', $this->format('created_at', $account['created_at'] ?? null, $timezone)],
                ['E-mail confirmado em', $this->format('email_verified_at', $account['email_verified_at'] ?? null, $timezone)],
                ['Última atividade registrada', $this->format('last_seen_at', $account['last_seen_at'] ?? null, $timezone)],
                ['Cidade', (string) (((array) ($export['tenant'] ?? []))['city'] ?? '') ?: '—'],
            ],
            'sections' => $sections,
            'requests' => array_map(fn ($request): array => [
                ['export' => 'Cópia dos dados', 'access' => 'Cópia dos dados', 'deletion' => 'Exclusão da conta'][((array) $request)['type']] ?? ((array) $request)['type'],
                $this->format('created_at', ((array) $request)['created_at'] ?? null, $timezone),
                ['completed' => 'Concluído', 'pending_confirmation' => 'Aguardando confirmação', 'confirmed' => 'Confirmado', 'canceled' => 'Cancelado', 'expired' => 'Expirado', 'received' => 'Recebido', 'ready' => 'Pronto'][((array) $request)['status']] ?? ((array) $request)['status'],
            ], $export['privacy_requests']),
        ];
    }

    private function format(string $column, mixed $value, string $timezone): string
    {
        if ($value === null || $value === '') {
            return '—';
        }
        if (is_bool($value)) {
            return $value ? 'Sim' : 'Não';
        }
        if (isset(self::VALUES[$column][$value])) {
            return self::VALUES[$column][$value];
        }
        if (in_array($column, self::MONEY, true)) {
            return MonthlyReportDocument::money((string) $value);
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            return CarbonImmutable::parse($value)->format('d/m/Y');
        }
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $value) === 1) {
            return CarbonImmutable::parse($value)->setTimezone($timezone)->format('d/m/Y H:i');
        }
        if (is_numeric($value) && str_contains((string) $value, '.')) {
            return str_replace('.', ',', (string) $value);
        }

        return (string) $value;
    }
}
