import { useCallback, useState, type ReactNode } from 'react'
import { ApiError } from '../../lib/api/ApiError'
import type { MonthPage } from '../../lib/api/contracts'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { Button } from '../ui/Button'
import { ErrorState, LoadingState } from '../ui/StatusViews'
import { useToast } from '../ui/toast/ToastContext'
import styles from './PaginatedMonthList.module.css'

const FIRST_PAGE = 1

export type PageFetcher<T> = (page: number, signal?: AbortSignal) => Promise<MonthPage<T>>

interface PaginatedMonthListProps<T> {
  /** Deve ser memorizado (useCallback) pelos parâmetros da consulta. */
  fetchPage: PageFetcher<T>
  /** Incrementado pelo pai após criar/editar/excluir, para recarregar. */
  refreshToken: number
  loadingLabel: string
  noun: { singular: string; plural: string }
  empty: ReactNode
  renderItems(items: T[]): ReactNode
}

/**
 * Lista paginada ("Carregar mais") de lançamentos de uma competência.
 * Montar com `key` pelos parâmetros, para descartar páginas extras na troca.
 */
export function PaginatedMonthList<T>({
  fetchPage,
  refreshToken,
  loadingLabel,
  noun,
  empty,
  renderItems,
}: PaginatedMonthListProps<T>) {
  const { notify } = useToast()
  const firstPageLoader = useCallback(
    (signal: AbortSignal) => fetchPage(FIRST_PAGE, signal),
    [fetchPage],
  )
  const firstPage = useApiResource(firstPageLoader, refreshToken)
  const [extraPages, setExtraPages] = useState<{ token: number; pages: MonthPage<T>[] }>({
    token: refreshToken,
    pages: [],
  })
  const [loadingMore, setLoadingMore] = useState(false)

  if (firstPage.isLoading) {
    return <LoadingState label={loadingLabel} />
  }

  if (firstPage.error || firstPage.data === null) {
    return <ErrorState error={firstPage.error ?? ApiError.network()} onRetry={firstPage.reload} />
  }

  // Páginas extras pertencem apenas à carga atual.
  const pages = extraPages.token === refreshToken ? extraPages.pages : []
  const lastPage = pages.at(-1) ?? firstPage.data
  const items = [firstPage.data, ...pages].flatMap((page) => page.data)
  const hasMore = lastPage.meta.current_page < lastPage.meta.last_page
  const total = firstPage.data.meta.total

  async function loadMore() {
    setLoadingMore(true)
    try {
      const next = await fetchPage(lastPage.meta.current_page + 1)
      setExtraPages({ token: refreshToken, pages: [...pages, next] })
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Falha ao carregar mais itens.', 'error')
    } finally {
      setLoadingMore(false)
    }
  }

  if (items.length === 0) {
    return empty
  }

  return (
    <div className={styles.wrapper}>
      <p className={styles.count}>
        {total} {total === 1 ? noun.singular : noun.plural}
      </p>
      {renderItems(items)}
      {hasMore && (
        <Button variant="ghost" fullWidth loading={loadingMore} onClick={() => void loadMore()}>
          Carregar mais
        </Button>
      )}
    </div>
  )
}
