import { useCallback } from 'react'
import { Link } from 'react-router'
import { Card } from '../../components/ui/Card'
import { Icon } from '../../components/icons/Icon'
import { ProgressBar } from '../../components/ui/ProgressBar'
import { LoadingState } from '../../components/ui/StatusViews'
import { formatCurrency } from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { fetchDailyTarget } from '../dailyTarget/dailyTargetApi'
import { STATUS_PRESENTATION } from '../dailyTarget/statusPresentation'
import styles from './DashboardPage.module.css'

interface DailyTargetSummaryCardProps {
  profileId: string
  month: string
}

/** Resumo da Meta do Dia no Dashboard, com atalho para o detalhe. */
export function DailyTargetSummaryCard({ profileId, month }: DailyTargetSummaryCardProps) {
  const loader = useCallback(
    (signal: AbortSignal) => fetchDailyTarget(profileId, month, signal),
    [profileId, month],
  )
  const target = useApiResource(loader)

  if (target.isLoading) {
    return (
      <Card title="Meta do Dia" titleId="dashboard-regua-title">
        <LoadingState label="Calculando sua meta…" />
      </Card>
    )
  }

  // Falhas da Meta do Dia não bloqueiam o Dashboard; o detalhe mostra o erro.
  if (target.data === null) {
    return null
  }

  const { result } = target.data

  return (
    <Card
      title="Meta do Dia"
      titleId="dashboard-regua-title"
      actions={
        <Link className={styles.cardLink} to="/regua">
          Ver detalhes <Icon name="chevronRight" size={14} />
        </Link>
      }
    >
      {result === null ? (
        <p className={styles.muted}>
          Configure sua Meta do Dia para saber quanto precisa receber em cada dia.{' '}
          <Link to="/regua">Configurar agora</Link>
        </p>
      ) : (
        <div className={styles.regua}>
          <p className={styles.reguaStatus}>
            <Icon name={STATUS_PRESENTATION[result.status].icon} size={16} />
            {STATUS_PRESENTATION[result.status].label}
          </p>
          {result.adjusted_daily_target !== null ? (
            <>
              <p className={styles.reguaValue}>
                <span className="tabular">{formatCurrency(result.received_today)}</span> de{' '}
                <strong className="tabular">{formatCurrency(result.adjusted_daily_target)}</strong>{' '}
                hoje
              </p>
              <ProgressBar
                percent={result.today_progress_percent ?? 0}
                tone={STATUS_PRESENTATION[result.status].tone}
                label="Progresso da meta de hoje"
              />
            </>
          ) : (
            <p className={styles.reguaValue}>
              Recebido no mês:{' '}
              <strong className="tabular">{formatCurrency(result.received_month)}</strong> de{' '}
              {formatCurrency(result.monthly_need)}
            </p>
          )}
          <p className={styles.muted}>
            Falta no mês: {formatCurrency(result.remaining_month)} · {result.remaining_planned_days}{' '}
            dias planejados restantes
          </p>
        </div>
      )}
    </Card>
  )
}
