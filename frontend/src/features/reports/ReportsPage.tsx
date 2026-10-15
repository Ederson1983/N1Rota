import { useCallback, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { Kpi } from '../../components/ui/Kpi'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { MonthlyReport } from '../../lib/api/contracts'
import {
  capitalize,
  formatCurrency,
  formatDistance,
  formatDuration,
  formatInteger,
  formatMonth,
} from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { COST_CATEGORY_LABELS } from '../costs/labels'
import { PLATFORM_LABELS } from '../earnings/labels'
import { PROFILE_LABELS } from '../profiles/labels'
import { useAuthenticatedSession } from '../session/SessionContext'
import { downloadMonthlyCsv, downloadMonthlyPdf, fetchMonthlyReport } from './reportsApi'
import styles from './ReportsPage.module.css'

const MONTH_LENGTH = 7

const COMPARISON_LABELS: Record<MonthlyReport['comparison']['metrics'][number]['metric'], string> =
  {
    received_net: 'Recebido',
    work_costs_total: 'Custos do trabalho',
    operating_result: 'Resultado operacional',
    final_balance: 'Saldo final',
  }

/** Relatório mensal (M12) com exportação CSV e PDF gerado no servidor. */
export function ReportsPage() {
  const { tenant, activeProfile, user } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)
  const [downloading, setDownloading] = useState<'csv' | 'pdf' | null>(null)
  const loader = useCallback(
    (signal: AbortSignal) => fetchMonthlyReport(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const report = useApiResource(loader)

  async function download(format: 'csv' | 'pdf') {
    setDownloading(format)
    try {
      await (format === 'pdf' ? downloadMonthlyPdf : downloadMonthlyCsv)(activeProfile.id, month)
    } catch (error) {
      notify(
        error instanceof ApiError
          ? error.message
          : format === 'pdf'
            ? 'Não foi possível gerar o PDF.'
            : 'Não foi possível exportar.',
        'error',
      )
    } finally {
      setDownloading(null)
    }
  }

  return (
    <>
      <PageHeader
        title="Relatório mensal"
        subtitle={`${user.name} · ${PROFILE_LABELS[activeProfile.profile_type]} · ${capitalize(formatMonth(month))}`}
        actions={
          <div className={styles.actions}>
            <MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />
            <Button
              variant="ghost"
              icon="report"
              loading={downloading === 'csv'}
              disabled={downloading !== null}
              onClick={() => void download('csv')}
            >
              Exportar CSV
            </Button>
            <Button
              variant="ghost"
              icon="report"
              loading={downloading === 'pdf'}
              disabled={downloading !== null}
              onClick={() => void download('pdf')}
            >
              Gerar PDF
            </Button>
          </div>
        }
      />
      {report.isLoading ? (
        <LoadingState label="Gerando relatório…" />
      ) : report.error || report.data === null ? (
        <ErrorState error={report.error ?? ApiError.network()} onRetry={report.reload} />
      ) : (
        <ReportContent report={report.data} />
      )}
    </>
  )
}

function ReportContent({ report }: { report: MonthlyReport }) {
  const { results, totals } = report
  const positive = Number(results.final_balance) >= 0

  return (
    <div className={styles.report}>
      <div className={styles.kpis}>
        <Kpi label="Recebido" value={formatCurrency(results.received_net)} tone="green" />
        <Kpi
          label="Custos do trabalho"
          value={formatCurrency(results.work_costs_total)}
          tone="red"
        />
        <Kpi
          label="Resultado operacional"
          value={formatCurrency(results.operating_result)}
          tone="amber"
        />
        <Kpi
          label="Saldo final"
          value={formatCurrency(results.final_balance)}
          tone={positive ? 'green' : 'red'}
          detail="após despesas e parcelas"
        />
      </div>

      <div className={styles.columns}>
        <Card title="Balanço do mês" titleId="report-balance-title">
          <dl className={styles.lines}>
            <Line label="Recebido (líquido)" value={results.received_net} positive />
            <Line label="Custos operacionais" value={report.costs.amount_total} />
            <Line label="Manutenção" value={report.vehicle.maintenance_total} />
            <Line label="Aluguel pago" value={report.vehicle.rental_paid_total} />
            <Line
              label="Despesas pessoais previstas"
              value={report.personal_expenses.planned_total}
            />
            <Line label="Parcelas do mês" value={report.debts.month_due_total} />
          </dl>
          <div className={`${styles.final} ${positive ? styles.positive : styles.negative}`}>
            <span>Saldo final</span>
            <strong className="tabular">{formatCurrency(results.final_balance)}</strong>
          </div>
        </Card>

        <Card title="Desempenho" titleId="report-performance-title">
          <dl className={styles.grid}>
            <Stat label="Corridas" value={formatInteger(totals.rides_count)} />
            <Stat label="Km rodados" value={formatDistance(totals.distance_km)} />
            <Stat label="Tempo trabalhado" value={formatDuration(totals.worked_minutes)} />
            <Stat label="Dias trabalhados" value={String(totals.worked_days)} />
            <Stat label="Média por corrida" value={money(report.kpis.received_per_ride)} />
            <Stat label="Recebido por hora" value={money(report.kpis.received_per_hour)} />
            <Stat label="Recebido por km" value={money(report.kpis.received_per_km)} />
            <Stat label="Resultado por hora" value={money(report.kpis.result_per_hour)} />
          </dl>
        </Card>
      </div>

      <div className={styles.columns}>
        <Card
          title={`Comparação com ${capitalize(formatMonth(report.comparison.previous_month))}`}
          titleId="report-comparison-title"
        >
          <ul className={styles.comparison}>
            {report.comparison.metrics.map((row) => {
              const up = Number(row.difference) >= 0
              const good = row.metric === 'work_costs_total' ? !up : up
              return (
                <li key={row.metric}>
                  <span>{COMPARISON_LABELS[row.metric]}</span>
                  <span className="tabular">{formatCurrency(row.current)}</span>
                  <span className={`tabular ${good ? styles.good : styles.bad}`}>
                    {up ? '▲' : '▼'} {formatCurrency(row.difference.replace('-', ''))}
                    {row.percent !== null && ` (${row.percent}%)`}
                  </span>
                </li>
              )
            })}
          </ul>
        </Card>

        <Card title="Detalhamento" titleId="report-details-title">
          <h3 className={styles.subTitle}>Recebido por plataforma</h3>
          <dl className={styles.lines}>
            {report.by_platform.length === 0 && <p className={styles.muted}>Sem ganhos no mês.</p>}
            {report.by_platform.map((row) => (
              <Line
                key={row.platform}
                label={PLATFORM_LABELS[row.platform]}
                value={row.received_total}
                positive
              />
            ))}
          </dl>
          <h3 className={styles.subTitle}>Custos por categoria</h3>
          <dl className={styles.lines}>
            {report.costs.by_category.length === 0 && (
              <p className={styles.muted}>Sem custos no mês.</p>
            )}
            {report.costs.by_category.map((row) => (
              <Line
                key={row.category}
                label={COST_CATEGORY_LABELS[row.category]}
                value={row.amount_total}
              />
            ))}
          </dl>
          <h3 className={styles.subTitle}>Compromissos</h3>
          <dl className={styles.lines}>
            <Line label="Despesas pagas" value={report.personal_expenses.paid_total} />
            <Line label="Parcelas pagas" value={report.debts.month_paid_total} />
            <Line label="Saldo devedor total" value={report.debts.outstanding_balance} />
            {report.mei && <Line label="DAS do mês" value={report.mei.das_amount} />}
          </dl>
        </Card>
      </div>
    </div>
  )
}

function money(value: string | null): string {
  return value === null ? '—' : formatCurrency(value)
}

function Line({
  label,
  value,
  positive = false,
}: {
  label: string
  value: string
  positive?: boolean
}) {
  return (
    <div className={styles.line}>
      <dt>{label}</dt>
      <dd className={`tabular ${positive ? styles.good : ''}`}>{formatCurrency(value)}</dd>
    </div>
  )
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div className={styles.stat}>
      <dt>{label}</dt>
      <dd className="tabular">{value}</dd>
    </div>
  )
}
