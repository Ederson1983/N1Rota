import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { TextField } from '../../components/ui/Field'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { formatCurrency } from '../../lib/format'
import { formatPhone } from '../../lib/phone'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { changeAccountStatus, fetchAccount, type AdminAccount } from './adminApi'
import { useAdminErrorHandler, useAdminSession } from './AdminSessionContext'
import { NotesCard } from './AdminShared'
import {
  ACCOUNT_STATUS_LABELS,
  ORIGIN_LABELS,
  PRIVACY_STATUS_LABELS,
  PRIVACY_TYPE_LABELS,
  SUBSCRIPTION_LABELS,
  TRANSACTION_LABELS,
  formatBrasiliaDateTime,
  formatDate,
  formatDateTime,
} from './labels'
import styles from './AdminPages.module.css'

/** Detalhe comercial da conta. A consulta é registrada na auditoria. */
export function AdminAccountDetailPage() {
  const { id = '' } = useParams()
  const [refresh, setRefresh] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchAccount(id, signal), [id])
  const resource = useApiResource(loader, refresh)
  const onError = useAdminErrorHandler()

  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  return (
    <>
      <PageHeader
        title="Cliente"
        subtitle="Situação comercial — sem acesso aos lançamentos financeiros do motorista"
      />
      <p>
        <Link to="/admin/clientes">← Voltar para clientes</Link>
      </p>
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {resource.data && (
        <div className={styles.columns}>
          <Card title={resource.data.name} titleId="account-title">
            <dl className={styles.facts}>
              <div>
                <dt>E-mail</dt>
                <dd>{resource.data.email}</dd>
              </div>
              <div>
                <dt>Telefone/WhatsApp</dt>
                <dd>
                  {resource.data.phone ? (
                    <>
                      {formatPhone(resource.data.phone)}
                      {resource.data.whatsapp_url && (
                        <>
                          {' · '}
                          <a
                            href={resource.data.whatsapp_url}
                            target="_blank"
                            rel="noopener noreferrer"
                          >
                            Abrir WhatsApp
                          </a>
                        </>
                      )}
                    </>
                  ) : (
                    'Não informado'
                  )}
                </dd>
              </div>
              <div>
                <dt>Última atividade</dt>
                <dd>
                  {resource.data.last_seen_at
                    ? formatBrasiliaDateTime(resource.data.last_seen_at)
                    : 'Sem atividade registrada'}
                </dd>
              </div>
              <div>
                <dt>Situação</dt>
                <dd>{ACCOUNT_STATUS_LABELS[resource.data.status]}</dd>
              </div>
              <div>
                <dt>E-mail confirmado</dt>
                <dd>{resource.data.email_verified ? 'Sim' : 'Não'}</dd>
              </div>
              <div>
                <dt>Cadastro</dt>
                <dd>{formatDate(resource.data.created_at)}</dd>
              </div>
              <div>
                <dt>Assinatura</dt>
                <dd>
                  {SUBSCRIPTION_LABELS[resource.data.subscription.status]}
                  {resource.data.subscription.is_simulated && ' (simulada)'}
                </dd>
              </div>
              <div>
                <dt>Vigência até</dt>
                <dd>{formatDate(resource.data.subscription.current_period_end)}</dd>
              </div>
              <div>
                <dt>Plano</dt>
                <dd>
                  {resource.data.subscription.id ? (
                    <Link to={`/admin/assinaturas/${resource.data.subscription.id}`}>
                      {resource.data.subscription.plan_name}
                    </Link>
                  ) : (
                    '—'
                  )}
                </dd>
              </div>
              <div>
                <dt>Origem</dt>
                <dd>
                  {ORIGIN_LABELS[resource.data.origin.channel]}
                  {resource.data.origin.utm_source && ` · ${resource.data.origin.utm_source}`}
                </dd>
              </div>
            </dl>
            <StatusForm
              account={resource.data}
              onChanged={() => setRefresh((value) => value + 1)}
            />
          </Card>

          <Card title="Histórico comercial" titleId="history-title">
            {resource.data.history.length === 0 ? (
              <p className={styles.muted}>Nenhum evento de assinatura ou pagamento.</p>
            ) : (
              <ol className={styles.timeline}>
                {resource.data.history.map((entry, index) => (
                  <li key={`${entry.occurred_at}-${index}`}>
                    <span className={styles.muted}>{formatDateTime(entry.occurred_at)}</span>
                    {entry.kind === 'transition' ? (
                      <span>
                        Assinatura {entry.plan_code}:{' '}
                        {SUBSCRIPTION_LABELS[entry.from_status ?? ''] ?? 'criada'} →{' '}
                        {SUBSCRIPTION_LABELS[entry.to_status ?? '']}
                      </span>
                    ) : (
                      <span>
                        Pagamento{' '}
                        {TRANSACTION_LABELS[entry.payment_status ?? ''] ?? entry.payment_status} ·{' '}
                        {formatCurrency(entry.amount ?? '0')}
                        {entry.is_simulated && ' · simulado'}
                      </span>
                    )}
                  </li>
                ))}
              </ol>
            )}
          </Card>

          <Card title="Privacidade (LGPD)" titleId="privacy-requests-title">
            {resource.data.privacy_requests.length === 0 ? (
              <p className={styles.muted}>Nenhum pedido de cópia ou exclusão.</p>
            ) : (
              <ol className={styles.timeline}>
                {resource.data.privacy_requests.map((request) => (
                  <li key={request.id}>
                    <span className={styles.muted}>{formatDateTime(request.created_at)}</span>
                    <span>
                      {PRIVACY_TYPE_LABELS[request.type] ?? request.type} ·{' '}
                      {PRIVACY_STATUS_LABELS[request.status] ?? request.status}
                    </span>
                    {request.scheduled_for && (
                      <small>Apagamento previsto: {formatDate(request.scheduled_for)}</small>
                    )}
                    {request.note && <small>{request.note}</small>}
                  </li>
                ))}
              </ol>
            )}
            <p className={styles.muted}>O conteúdo das cópias nunca fica visível para a equipe.</p>
          </Card>

          <NotesCard targetType="account" targetId={resource.data.id} />
        </div>
      )}
    </>
  )
}

function StatusForm({ account, onChanged }: { account: AdminAccount; onChanged(): void }) {
  const { admin } = useAdminSession()
  const { notify } = useToast()
  const [reason, setReason] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  if (!admin?.can_manage_accounts) {
    return <p className={styles.muted}>Seu papel permite apenas consulta.</p>
  }

  if (account.status !== 'active' && account.status !== 'suspended') {
    return (
      <Alert tone="info">
        {account.status === 'pending_activation'
          ? 'Esta conta exige pagamento confirmado e validação do e-mail; não pode ser ativada manualmente aqui.'
          : 'Conta em processo de exclusão: a situação não pode ser alterada.'}
      </Alert>
    )
  }

  const target = account.status === 'active' ? 'suspended' : 'active'

  async function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await changeAccountStatus(account.id, target, reason)
      notify(target === 'suspended' ? 'Conta suspensa.' : 'Conta reativada.')
      setReason('')
      onChanged()
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <form className={styles.statusForm} onSubmit={submit} noValidate>
      <TextField
        label="Motivo (registrado na auditoria)"
        value={reason}
        required
        error={error?.fieldError('reason')}
        onChange={(event) => setReason(event.target.value)}
      />
      {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
      <Button
        type="submit"
        variant={target === 'suspended' ? 'danger' : 'success'}
        loading={submitting}
      >
        {target === 'suspended' ? 'Suspender conta' : 'Reativar conta'}
      </Button>
    </form>
  )
}
