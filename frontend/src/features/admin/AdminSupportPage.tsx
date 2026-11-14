import { useCallback, useEffect, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { apiRequest } from '../../lib/api/http'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useAdminErrorHandler } from './AdminSessionContext'
import { formatDateTime } from './labels'
import { Pagination } from './Pagination'
import styles from './AdminPages.module.css'

interface SupportRow {
  protocol: string
  kind: 'bug' | 'question' | 'request' | 'contact'
  subject: string
  status: 'open' | 'closed'
  team_status: string
  product_version: string | null
  origin_reference: string | null
  account: string
  messages: number
  updated_at: string
  central_url: string | null
}
interface SupportDetail extends Omit<SupportRow, 'messages'> {
  messages: SupportMessage[]
}
interface SupportMessage {
  author: 'customer' | 'team'
  author_name: string | null
  body: string
  created_at: string
}

const KIND: Record<SupportRow['kind'], string> = {
  bug: 'Defeito',
  question: 'Dúvida',
  request: 'Solicitação',
  contact: 'Pedido de contato',
}
const TEAM: Record<string, string> = {
  open: 'Recebido',
  in_progress: 'Em atendimento',
  waiting_customer: 'Aguardando cliente',
  resolved: 'Resolvido',
  closed: 'Encerrado',
}

/**
 * Suporte no painel (somente leitura). O atendimento — atribuir, responder, mudar o andamento — é
 * feito na Nissitech Central, em fila única; aqui a equipe consulta o protocolo original e navega.
 */
export function AdminSupportPage() {
  const [page, setPage] = useState(1)
  const [status, setStatus] = useState<'open' | 'closed' | ''>('open')
  // Link da Central ("Ver no administrativo do produto"): abre direto a conversa do protocolo.
  const [selected, setSelected] = useState<string | null>(() =>
    new URLSearchParams(window.location.search).get('protocolo'),
  )
  const loader = useCallback(
    (signal: AbortSignal) =>
      apiRequest<{ data: SupportRow[]; meta: { current_page: number; last_page: number } }>(
        '/admin/support',
        { query: { page: String(page), status: status || undefined }, signal },
      ),
    [page, status],
  )
  const resource = useApiResource(loader)
  const onError = useAdminErrorHandler()
  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  return (
    <>
      <PageHeader
        title="Suporte"
        subtitle="Protocolos abertos pelos titulares no N1Rota. O atendimento da equipe é feito na Nissitech Central."
      />
      <div className={styles.filters}>
        <label htmlFor="suporte-status">Mostrar </label>
        <select
          id="suporte-status"
          value={status}
          onChange={(e) => {
            setStatus(e.target.value as typeof status)
            setPage(1)
          }}
        >
          <option value="open">Em andamento</option>
          <option value="closed">Encerrados</option>
          <option value="">Todos</option>
        </select>
      </div>
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {resource.data && resource.data.data.length === 0 && (
        <EmptyState
          icon="alert"
          title="Nenhum protocolo"
          description="Os pedidos de ajuda aparecem aqui."
        />
      )}
      {resource.data && resource.data.data.length > 0 && (
        <>
          <div className={styles.tableWrap}>
            <table className={styles.table}>
              <thead>
                <tr>
                  <th scope="col">Protocolo</th>
                  <th scope="col">Conta</th>
                  <th scope="col">Assunto</th>
                  <th scope="col">Andamento</th>
                  <th scope="col">Atualizado</th>
                  <th scope="col">Ações</th>
                </tr>
              </thead>
              <tbody>
                {resource.data.data.map((row) => (
                  <tr key={row.protocol}>
                    <td>
                      {row.protocol}
                      <small>{KIND[row.kind]}</small>
                    </td>
                    <td>{row.account}</td>
                    <td>
                      {row.subject}
                      {row.product_version && <small>versão {row.product_version}</small>}
                    </td>
                    <td>
                      {row.status === 'closed'
                        ? 'Encerrado pelo cliente'
                        : (TEAM[row.team_status] ?? row.team_status)}
                    </td>
                    <td>{formatDateTime(row.updated_at)}</td>
                    <td>
                      <button type="button" onClick={() => setSelected(row.protocol)}>
                        Ver conversa
                      </button>
                      {row.central_url && (
                        <a href={row.central_url} rel="noopener">
                          Atender na Central
                        </a>
                      )}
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
      {selected && <SupportConversation protocol={selected} onClose={() => setSelected(null)} />}
    </>
  )
}

function SupportConversation({ protocol, onClose }: { protocol: string; onClose: () => void }) {
  const loader = useCallback(
    (signal: AbortSignal) =>
      apiRequest<{ data: SupportDetail }>(`/admin/support/${encodeURIComponent(protocol)}`, {
        signal,
      }),
    [protocol],
  )
  const resource = useApiResource(loader)
  return (
    <section aria-labelledby="suporte-conversa" className={styles.section}>
      <h2 id="suporte-conversa">Conversa do protocolo {protocol}</h2>
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {resource.data && (
        <>
          {!resource.data.data.central_url && (
            <Alert tone="warning">
              Endereço da Central não configurado (N1ROTA_CENTRAL_ADMIN_URL).
            </Alert>
          )}
          <ol>
            {resource.data.data.messages.map((m, i) => (
              <li key={`${m.created_at}-${i}`}>
                <strong>
                  {m.author === 'team' ? `${m.author_name ?? 'Equipe'} (equipe)` : 'Cliente'}
                </strong>{' '}
                · {formatDateTime(m.created_at)}
                <p className={styles.preWrap}>{m.body}</p>
              </li>
            ))}
          </ol>
        </>
      )}
      <button type="button" onClick={onClose}>
        Fechar
      </button>
    </section>
  )
}
