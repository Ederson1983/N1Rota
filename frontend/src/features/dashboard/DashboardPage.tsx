import { useCallback, useState } from 'react'
import { Link } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { Kpi } from '../../components/ui/Kpi'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import type { MonthlySummary } from '../../lib/api/contracts'
import { formatCurrency, formatDistance, formatDuration, formatInteger } from '../../lib/format'
import { useApiResource, type ApiResource } from '../../lib/hooks/useApiResource'
import { fetchMonthlySummary } from '../earnings/earningsApi'
import { PLATFORM_LABELS } from '../earnings/labels'
import { PROFILE_LABELS } from '../profiles/labels'
import { useAuthenticatedSession } from '../session/SessionContext'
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
      <DashboardContent resource={summary} />
    </>
  )
}

function DashboardContent({ resource }: { resource: ApiResource<MonthlySummary> }) {
  if (resource.isLoading) {
    return <LoadingState label="Calculando indicadores…" />
  }

  if (resource.error || resource.data === null) {
    return <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
  }

  const { totals, by_platform: byPlatform, by_amount_basis: byBasis } = resource.data

  if (totals.entries_count === 0) {
    return (
      <Card>
        <EmptyState
          icon="earnings"
          title="Nenhum ganho registrado neste mês"
          description="Comece registrando suas corridas para ver seus indicadores."
          action={
            <Link className={styles.cta} to="/ganhos#registrar">
              Registrar ganho
            </Link>
          }
        />
      </Card>
    )
  }

  return (
    <div className={styles.content}>
      <div className={styles.kpis}>
        <Kpi
          label="Recebido no mês"
          value={formatCurrency(totals.received_total)}
          detail={`inclui ${formatCurrency(totals.tips_total)} em gorjetas`}
          tone="green"
        />
        <Kpi
          label="Corridas"
          value={formatInteger(totals.rides_count)}
          detail={`${totals.worked_days} ${totals.worked_days === 1 ? 'dia trabalhado' : 'dias trabalhados'}`}
          tone="amber"
        />
        <Kpi label="Km rodados" value={formatDistance(totals.distance_km)} tone="blue" />
        <Kpi
          label="Tempo trabalhado"
          value={formatDuration(totals.worked_minutes)}
          detail={`${totals.entries_count} ${totals.entries_count === 1 ? 'lançamento' : 'lançamentos'}`}
        />
      </div>

      {Number(byBasis.gross) > 0 && (
        <Alert tone="info">
          {formatCurrency(byBasis.gross)} deste mês foram informados como valor bruto (antes da taxa
          da plataforma).
        </Alert>
      )}

      <Card title="Recebido por plataforma" titleId="by-platform-title">
        <PlatformBreakdown rows={byPlatform} />
      </Card>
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
