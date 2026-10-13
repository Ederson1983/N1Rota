import { useCallback, useEffect, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { fetchAudit } from './adminApi'
import { useAdminErrorHandler } from './AdminSessionContext'
import { AUDIT_ACTION_LABELS, formatDateTime } from './labels'
import { Pagination } from './Pagination'
import styles from './AdminPages.module.css'

/** Trilha de auditoria do painel (somente leitura). */
export function AdminAuditPage() {
  const [page, setPage] = useState(1)
  const loader = useCallback((signal: AbortSignal) => fetchAudit(page, signal), [page])
  const resource = useApiResource(loader)
  const onError = useAdminErrorHandler()

  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  return (
    <>
      <PageHeader title="Auditoria" subtitle="Operações realizadas no painel" />
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {resource.data && resource.data.data.length === 0 && (
        <EmptyState
          icon="report"
          title="Nenhum registro"
          description="As operações do painel aparecem aqui."
        />
      )}
      {resource.data && resource.data.data.length > 0 && (
        <>
          <div className={styles.tableWrap}>
            <table className={styles.table}>
              <thead>
                <tr>
                  <th scope="col">Quando</th>
                  <th scope="col">Quem</th>
                  <th scope="col">Operação</th>
                  <th scope="col">Detalhes</th>
                </tr>
              </thead>
              <tbody>
                {resource.data.data.map((entry) => (
                  <tr key={entry.id}>
                    <td>{formatDateTime(entry.created_at)}</td>
                    <td>
                      {entry.admin_name ?? '—'}
                      {entry.ip_address && <small>{entry.ip_address}</small>}
                    </td>
                    <td>{AUDIT_ACTION_LABELS[entry.action] ?? entry.action}</td>
                    <td>
                      {entry.target_id && (
                        <small>
                          {entry.target_type} {entry.target_id}
                        </small>
                      )}
                      {Object.entries(entry.details).map(([key, value]) => (
                        <small key={key}>
                          {key}: {String(value)}
                        </small>
                      ))}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          <Pagination
            page={resource.data.meta.current_page}
            lastPage={resource.data.meta.last_page}
            onChange={setPage}
          />
        </>
      )}
    </>
  )
}
