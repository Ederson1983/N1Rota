import { useCallback } from 'react'
import { PaginatedMonthList } from '../../components/data/PaginatedMonthList'
import { EmptyState } from '../../components/ui/StatusViews'
import type { Earning } from '../../lib/api/contracts'
import { listEarnings } from './earningsApi'
import { EarningList } from './EarningList'

interface MonthEarningsProps {
  profileId: string
  month: string
  refreshToken: number
  onEdit(earning: Earning): void
  onDelete(earning: Earning): void
}

/** Ganhos paginados de uma competência. */
export function MonthEarnings({
  profileId,
  month,
  refreshToken,
  onEdit,
  onDelete,
}: MonthEarningsProps) {
  const fetchPage = useCallback(
    (page: number, signal?: AbortSignal) => listEarnings(profileId, month, page, signal),
    [profileId, month],
  )

  return (
    <PaginatedMonthList
      fetchPage={fetchPage}
      refreshToken={refreshToken}
      loadingLabel="Carregando ganhos…"
      noun={{ singular: 'lançamento', plural: 'lançamentos' }}
      empty={
        <EmptyState
          icon="earnings"
          title="Nenhum ganho neste mês"
          description="Registre suas corridas para acompanhar quanto você realmente ganha."
        />
      }
      renderItems={(earnings) => (
        <EarningList earnings={earnings} onEdit={onEdit} onDelete={onDelete} />
      )}
    />
  )
}
