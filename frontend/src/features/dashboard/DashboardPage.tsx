import { useCallback, useState, type ReactNode } from 'react'
import { Link } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { Kpi } from '../../components/ui/Kpi'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import type { MeiDashboardAlert, MonthlySummary } from '../../lib/api/contracts'
import { formatCurrency, formatDistance, formatDuration, formatInteger } from '../../lib/format'
import { useApiResource, type ApiResource } from '../../lib/hooks/useApiResource'
import { fetchMonthlySummary } from '../earnings/earningsApi'
import { COST_CATEGORY_LABELS } from '../costs/labels'
import { PLATFORM_LABELS } from '../earnings/labels'
import { PROFILE_LABELS } from '../profiles/labels'
import { useAuthenticatedSession } from '../session/SessionContext'
import { BalanceCard } from './BalanceCard'
import { DailyTargetSummaryCard } from './DailyTargetSummaryCard'
import styles from './DashboardPage.module.css'

const MONTH_LENGTH = 7

export function DashboardPage() {
  const { user, tenant, activeProfile } = useAuthenticatedSession()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)

  const loader = useCallback(
    (signal: AbortSignal) => fetchMonthlySummary(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const summary = useApiResource<MonthlySummary>(loader)

  return (
    <>
      <PageHeader
        title="Dashboard"
        subtitle={`${user.name} · ${PROFILE_LABELS[activeProfile.profile_type]}`}
        actions={<MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />}
      />
      <DashboardContent resource={summary}>
        <DailyTargetSummaryCard profileId={activeProfile.id} month={month} />
      </DashboardContent>
    </>
  )
}

function DashboardContent({
  resource,
  children,
}: {
  resource: ApiResource<MonthlySummary>
  /** Conteúdo inserido após os indicadores principais (Meta do Dia). */
  children?: ReactNode
}) {
  if (resource.isLoading) {
    return <LoadingState label="Calculando indicadores…" />
  }

  if (resource.error || resource.data === null) {
    return <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
  }

  const { totals, by_platform: byPlatform, costs, results } = resource.data

  const hasAnyEntry =
    totals.entries_count > 0 ||
    costs.entries_count > 0 ||
    Number(resource.data.results.final_balance) !== 0

  if (!hasAnyEntry) {
    return (
      <div className={styles.content}>
        {children}
        <Card>
          <EmptyState
            icon="earnings"
            title="Nenhum lançamento neste mês"
            description="Registre suas corridas e custos para ver seus indicadores."
            action={
              <Link className={styles.cta} to="/ganhos#registrar">
                Registrar ganho
              </Link>
            }
          />
        </Card>
      </div>
    )
  }

  const positiveResult = Number(results.operating_result) >= 0

  return (
    <div className={styles.content}>
      <div className={styles.kpis}>
        <Kpi
          label="Recebido (líquido)"
          value={formatCurrency(results.received_net)}
          detail={`inclui ${formatCurrency(totals.tips_total)} em gorjetas`}
          tone="green"
        />
        <Kpi
          label="Custos operacionais"
          value={formatCurrency(costs.amount_total)}
          detail={`${costs.entries_count} ${costs.entries_count === 1 ? 'lançamento' : 'lançamentos'}`}
          tone="red"
        />
        <Kpi
          label="Resultado após custos"
          value={formatCurrency(results.operating_result)}
          detail={
            positiveResult ? 'recebido − custos operacionais' : 'custos maiores que o recebido'
          }
          tone={positiveResult ? 'amber' : 'red'}
        />
        <Kpi
          label="Resultado por km"
          value={
            results.operating_result_per_km === null
              ? '—'
              : `${formatCurrency(results.operating_result_per_km)}/km`
          }
          detail={formatDistance(totals.distance_km)}
          tone="blue"
        />
      </div>

      {Number(results.unconverted_gross_amount) > 0 && (
        <Alert tone="warning">
          {formatCurrency(results.unconverted_gross_amount)} foram lançados como valor bruto e não
          entram no recebido até você informar a taxa da plataforma na{' '}
          <Link to="/regua">Meta do Dia</Link>.
        </Alert>
      )}

      {resource.data.mei_alert && <MeiLimitNotice alert={resource.data.mei_alert} />}

      {children}

      <BalanceCard summary={resource.data} />

      <div className={styles.kpis}>
        <Kpi
          label="Corridas"
          value={formatInteger(totals.rides_count)}
          detail={`${totals.worked_days} ${totals.worked_days === 1 ? 'dia trabalhado' : 'dias trabalhados'}`}
        />
        <Kpi label="Km rodados" value={formatDistance(totals.distance_km)} />
        <Kpi
          label="Tempo trabalhado"
          value={formatDuration(totals.worked_minutes)}
          detail={`${totals.entries_count} ${totals.entries_count === 1 ? 'ganho' : 'ganhos'}`}
        />
        <Kpi label="Gorjetas" value={formatCurrency(totals.tips_total)} />
      </div>

      <div className={styles.columns}>
        {byPlatform.length > 0 && (
          <Card title="Recebido por plataforma" titleId="by-platform-title">
            <PlatformBreakdown rows={byPlatform} />
          </Card>
        )}
        {costs.by_category.length > 0 && (
          <Card title="Custos por categoria" titleId="by-category-title">
            <ul className={styles.breakdown}>
              {costs.by_category.map((row) => (
                <li key={row.category} className={styles.breakdownLabel}>
                  <span>{COST_CATEGORY_LABELS[row.category]}</span>
                  <span className={`${styles.costValue} tabular`}>
                    {formatCurrency(row.amount_total)}
                  </span>
                </li>
              ))}
            </ul>
          </Card>
        )}
      </div>
    </div>
  )
}

function PlatformBreakdown({ rows }: { rows: MonthlySummary['by_platform'] }) {
  // Proporção apenas visual (largura da barra); valores exibidos vêm da API.
  const largest = Math.max(...rows.map((row) => Number(row.received_total)), 1)

  return (
    <ul className={styles.breakdown}>
      {rows.map((row) => (
        <li key={row.platform} className={styles.breakdownRow}>
          <div className={styles.breakdownLabel}>
            <span>{PLATFORM_LABELS[row.platform]}</span>
            <span className={`${styles.breakdownValue} tabular`}>
              {formatCurrency(row.received_total)}
            </span>
          </div>
          <div className={styles.bar} aria-hidden="true">
            <div
              className={styles.barFill}
              style={{ width: `${(Number(row.received_total) / largest) * 100}%` }}
            />
          </div>
          <span className={styles.breakdownMeta}>
            {row.entries_count} {row.entries_count === 1 ? 'lançamento' : 'lançamentos'}
          </span>
        </li>
      ))}
    </ul>
  )
}

const MEI_NOTICE: Record<
  MeiDashboardAlert['status'],
  { tone: 'warning' | 'danger'; text: string }
> = {
  attention: {
    tone: 'warning',
    text: 'já passou de 75% do limite que você informou.',
  },
  critical: {
    tone: 'warning',
    text: 'já passou de 90% do limite que você informou.',
  },
  reached: { tone: 'danger', text: 'chegou ao limite que você informou.' },
  exceeded: { tone: 'danger', text: 'passou do limite que você informou.' },
}

/** Aviso resumido do limite do MEI: não bloqueia nada e leva ao módulo. */
function MeiLimitNotice({ alert }: { alert: MeiDashboardAlert }) {
  const notice = MEI_NOTICE[alert.status]

  return (
    <Alert tone={notice.tone}>
      O faturamento do MEI em {alert.year} {notice.text}{' '}
      <Link to="/mei">Ver MEI &amp; impostos</Link>
    </Alert>
  )
}
