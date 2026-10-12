import { useCallback, useState } from 'react'
import { Button } from '../../components/ui/Button'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { Earning, EarningsPage } from '../../lib/api/contracts'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { listEarnings } from './earningsApi'
import { EarningList } from './EarningList'
import styles from './MonthEarnings.module.css'

const FIRST_PAGE = 1

interface MonthEarningsProps {
  profileId: string
  month: string
  /** Incrementado pelo pai após criar/editar/excluir, para recarregar. */
  refreshToken: number
  onEdit(earning: Earning): void
  onDelete(earning: Earning): void
}

/**
 * Lista paginada dos ganhos de uma competência. Montado com `key` por
 * perfil + mês, de modo que as páginas extras são descartadas na troca.
 */
export function MonthEarnings({
  profileId,
  month,
  refreshToken,
  onEdit,
  onDelete,
}: MonthEarningsProps) {
  const { notify } = useToast()
  const loader = useCallback(
    (signal: AbortSignal) => listEarnings(profileId, month, FIRST_PAGE, signal),
    [profileId, month],
  )
  const firstPage = useApiResource<EarningsPage>(loader, refreshToken)
  const [extraPages, setExtraPages] = useState<{ token: number; pages: EarningsPage[] }>({
    token: refreshToken,
    pages: [],
  })
  const [loadingMore, setLoadingMore] = useState(false)

  if (firstPage.isLoading) {
    return <LoadingState label="Carregando ganhos…" />
  }

  if (firstPage.error || firstPage.data === null) {
    return <ErrorState error={firstPage.error ?? ApiError.network()} onRetry={firstPage.reload} />
  }

  // Páginas extras pertencem apenas à carga atual.
  const pages = extraPages.token === refreshToken ? extraPages.pages : []
  const lastPage = pages.at(-1) ?? firstPage.data
  const earnings = [firstPage.data, ...pages].flatMap((page) => page.data)
  const hasMore = lastPage.meta.current_page < lastPage.meta.last_page

  async function loadMore() {
    setLoadingMore(true)
    try {
      const next = await listEarnings(profileId, month, lastPage.meta.current_page + 1)
      setExtraPages({ token: refreshToken, pages: [...pages, next] })
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Falha ao carregar mais ganhos.', 'error')
    } finally {
      setLoadingMore(false)
    }
  }

  if (earnings.length === 0) {
    return (
      <EmptyState
        icon="earnings"
        title="Nenhum ganho neste mês"
        description="Registre suas corridas para acompanhar quanto você realmente ganha."
      />
    )
  }

  return (
    <div className={styles.wrapper}>
      <p className={styles.count}>
        {firstPage.data.meta.total} {firstPage.data.meta.total === 1 ? 'lançamento' : 'lançamentos'}
      </p>
      <EarningList earnings={earnings} onEdit={onEdit} onDelete={onDelete} />
      {hasMore && (
        <Button variant="ghost" fullWidth loading={loadingMore} onClick={() => void loadMore()}>
          Carregar mais
        </Button>
      )}
    </div>
  )
}
