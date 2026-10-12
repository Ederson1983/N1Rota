import { useCallback } from 'react'
import { Card } from '../../components/ui/Card'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import type { MonthlySummary } from '../../lib/api/contracts'
import { formatCurrency } from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { fetchMonthlySummary } from '../earnings/earningsApi'
import { COST_CATEGORY_LABELS } from './labels'
import styles from './CostsSummary.module.css'

interface CostsSummaryProps {
  profileId: string
  month: string
  refreshToken: number
}

const LITERS_FORMATTER = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 1 })

/** Total do mês e distribuição por categoria, somados no servidor. */
export function CostsSummary({ profileId, month, refreshToken }: CostsSummaryProps) {
  const loader = useCallback(
    (signal: AbortSignal) => fetchMonthlySummary(profileId, month, signal),
    [profileId, month],
  )
  const summary = useApiResource(loader, refreshToken)

  return (
    <Card title="Total do mês" titleId="costs-summary-title">
      {summary.isLoading ? (
        <LoadingState label="Somando custos…" />
      ) : summary.error || summary.data === null ? (
        <ErrorState error={summary.error ?? ApiError.network()} onRetry={summary.reload} />
      ) : (
        <CostsBreakdown costs={summary.data.costs} />
      )}
    </Card>
  )
}

function CostsBreakdown({ costs }: { costs: MonthlySummary['costs'] }) {
  return (
    <>
      <p className={`${styles.total} tabular`}>{formatCurrency(costs.amount_total)}</p>
      {Number(costs.fuel_liters) > 0 && (
        <p className={styles.liters}>
          {LITERS_FORMATTER.format(Number(costs.fuel_liters))} litros de combustível
        </p>
      )}
      {costs.by_category.length > 0 && (
        <ul className={styles.categories}>
          {costs.by_category.map((row) => (
            <li key={row.category} className={styles.category}>
              <span>{COST_CATEGORY_LABELS[row.category]}</span>
              <span className={`${styles.amount} tabular`}>{formatCurrency(row.amount_total)}</span>
            </li>
          ))}
        </ul>
      )}
    </>
  )
}
