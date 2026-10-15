import { useCallback, useState, type FormEvent } from 'react'
import { Link, useParams } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { SelectField, TextField } from '../../components/ui/Field'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import { formatCurrency } from '../../lib/format'
import {
  cancelSubscriptionAsAdmin,
  fetchSubscription,
  reconcileSubscription,
  revokeCancellationAsAdmin,
  simulateEvent,
  type AdminSubscriptionDetail,
} from './commercialApi'
import { Fact, NotesCard } from './AdminShared'
import { useAdminResource } from './adminHooks'
import { useAdminSession } from './AdminSessionContext'
import {
  EVENT_REASON_LABELS,
  INTERVAL_LABELS,
  SIMULATION_LABELS,
  SOURCE_LABELS,
  SUBSCRIPTION_LABELS,
  TRANSACTION_LABELS,
  formatDate,
  formatDateTime,
} from './labels'
import styles from './AdminPages.module.css'

const WEBHOOK_LABELS: Record<string, string> = {
  processed: 'Processado',
  ignored: 'Ignorado',
  failed: 'Falhou',
  received: 'Recebido',
  processing: 'Processando',
}

/** Detalhe da assinatura com as ações permitidas ao papel. Consulta auditada. */
export function AdminSubscriptionDetailPage() {
  const { id = '' } = useParams()
  const [refresh, setRefresh] = useState(0)
  const loader = useCallback((signal: AbortSignal) => fetchSubscription(id, signal), [id])
  const resource = useAdminResource(loader, refresh)
  const reload = () => setRefresh((value) => value + 1)

  return (
    <>
      <PageHeader
        title="Assinatura"
        subtitle="Toda alteração passa pela máquina de estados do billing e fica na auditoria"
      />
      <p>
        <Link to="/admin/assinaturas">← Voltar para assinaturas</Link>
      </p>
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {resource.data && (
        <div className={styles.stack}>
          {resource.data.is_simulated && (
            <Alert tone="warning" title="Assinatura simulada">
              Provedor de pagamento simulado: nenhuma cobrança desta assinatura é real.
            </Alert>
          )}
          <div className={styles.columns}>
            <Summary subscription={resource.data} />
            <Actions subscription={resource.data} onChanged={reload} />
          </div>
          <div className={styles.columns}>
            <History subscription={resource.data} />
            <Payments subscription={resource.data} />
          </div>
          <div className={styles.columns}>
            <Webhooks subscription={resource.data} />
            <NotesCard targetType="subscription" targetId={resource.data.id} />
          </div>
        </div>
      )}
    </>
  )
}

function Summary({ subscription: s }: { subscription: AdminSubscriptionDetail }) {
  return (
    <Card title={s.customer.name ?? 'Conta removida'} titleId="subscription-summary-title">
      <dl className={styles.facts}>
        <Fact label="E-mail">{s.customer.email ?? '—'}</Fact>
        <Fact label="Cliente">
          {s.customer.id ? <Link to={`/admin/clientes/${s.customer.id}`}>Ver cadastro</Link> : '—'}
        </Fact>
        <Fact label="Situação">{SUBSCRIPTION_LABELS[s.status]}</Fact>
        <Fact label="Plano">{s.plan.name}</Fact>
        <Fact label="Valor contratado">
          {formatCurrency(s.price_amount)} {INTERVAL_LABELS[s.billing_interval]}
        </Fact>
        <Fact label="Contratada em">{formatDate(s.created_at)}</Fact>
        <Fact label="Período atual">
          {formatDate(s.current_period_start)} a {formatDate(s.current_period_end)}
        </Fact>
        <Fact label="Cancelamento">
          {s.cancel_requested_at
            ? `pedido em ${formatDate(s.cancel_requested_at)} (${SOURCE_LABELS[s.cancel_source ?? ''] ?? s.cancel_source}) · efetivo em ${formatDate(s.cancel_at)}`
            : '—'}
        </Fact>
        <Fact label="Provedor">{s.provider}</Fact>
        <Fact label="Referência no provedor">
          <span className={styles.mono}>{s.provider_subscription_ref ?? '—'}</span>
        </Fact>
      </dl>
    </Card>
  )
}

function Actions({
  subscription: s,
  onChanged,
}: {
  subscription: AdminSubscriptionDetail
  onChanged(): void
}) {
  const { admin } = useAdminSession()
  const { notify } = useToast()
  const [mode, setMode] = useState<'period_end' | 'immediate'>('period_end')
  const [reason, setReason] = useState('')
  const [simulation, setSimulation] = useState(s.simulations[0] ?? '')
  const [busy, setBusy] = useState<string | null>(null)
  const [error, setError] = useState<ApiError | null>(null)
  const canManage = admin?.permissions.includes('manage_subscriptions') ?? false
  const open = !['canceled', 'expired'].includes(s.status)
  const scheduled = s.cancel_requested_at !== null && open

  async function run(name: string, action: () => Promise<unknown>, message: string) {
    setBusy(name)
    setError(null)
    try {
      await action()
      notify(message)
      setReason('')
      onChanged()
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setBusy(null)
    }
  }

  if (!canManage) {
    return (
      <Card title="Ações" titleId="subscription-actions-title">
        <p className={styles.muted}>Seu papel permite apenas consulta.</p>
      </Card>
    )
  }

  function submitCancel(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    void run(
      'cancel',
      () => cancelSubscriptionAsAdmin(s.id, mode, reason),
      mode === 'immediate'
        ? 'Assinatura cancelada.'
        : 'Cancelamento agendado para o fim do período.',
    )
  }

  return (
    <Card title="Ações" titleId="subscription-actions-title">
      <div className={styles.stack}>
        {error && <Alert tone="danger">{error.message}</Alert>}

        {open && !scheduled && (
          <form className={styles.statusForm} onSubmit={submitCancel} noValidate>
            <SelectField
              label="Cancelamento"
              options={[
                { value: 'period_end', label: 'Ao fim do período pago (sem nova cobrança)' },
                { value: 'immediate', label: 'Imediato (encerra o acesso agora)' },
              ]}
              value={mode}
              onChange={(value) => setMode(value as 'period_end' | 'immediate')}
            />
            <TextField
              label="Motivo (registrado na auditoria)"
              value={reason}
              error={error?.fieldError('reason')}
              onChange={(event) => setReason(event.target.value)}
            />
            <Button
              type="submit"
              variant="danger"
              loading={busy === 'cancel'}
              disabled={busy !== null}
            >
              Cancelar assinatura
            </Button>
          </form>
        )}

        {scheduled && (
          <div className={styles.statusForm}>
            <p className={styles.muted}>Cancelamento agendado para {formatDate(s.cancel_at)}.</p>
            <TextField
              label="Motivo para desfazer"
              value={reason}
              error={error?.fieldError('reason')}
              onChange={(event) => setReason(event.target.value)}
            />
            <Button
              variant="ghost"
              loading={busy === 'revoke'}
              disabled={busy !== null}
              onClick={() =>
                void run(
                  'revoke',
                  () => revokeCancellationAsAdmin(s.id, reason),
                  'Cancelamento desfeito.',
                )
              }
            >
              Desfazer cancelamento
            </Button>
          </div>
        )}

        {s.simulations.length > 0 && (
          <div className={styles.statusForm}>
            <SelectField
              label="Cenário do provedor simulado"
              options={s.simulations.map((value) => ({
                value,
                label: SIMULATION_LABELS[value] ?? value,
              }))}
              value={simulation}
              onChange={setSimulation}
            />
            <div className={styles.actionsRow}>
              <Button
                variant="ghost"
                loading={busy === 'simulate'}
                disabled={busy !== null || simulation === ''}
                onClick={() =>
                  void run(
                    'simulate',
                    () => simulateEvent(s.id, simulation),
                    'Cenário simulado aplicado.',
                  )
                }
              >
                Aplicar cenário (simulação)
              </Button>
              <Button
                variant="subtle"
                loading={busy === 'reconcile'}
                disabled={busy !== null}
                onClick={() =>
                  void run(
                    'reconcile',
                    () => reconcileSubscription(s.id),
                    'Reconciliação concluída.',
                  )
                }
              >
                Reconciliar
              </Button>
            </div>
            <p className={styles.muted}>
              Os cenários passam pelo mesmo caminho dos webhooks reais (assinatura, idempotência e
              máquina de estados).
            </p>
          </div>
        )}

        {!s.is_simulated && (
          <p className={styles.muted}>
            Troca de plano, consulta de cobranças no provedor e reconciliação dependem da integração
            do pagamento online (ainda não contratada).
          </p>
        )}
      </div>
    </Card>
  )
}

function History({ subscription: s }: { subscription: AdminSubscriptionDetail }) {
  return (
    <Card title="Histórico" titleId="subscription-history-title">
      <ol className={styles.timeline}>
        {s.history.map((event, index) => (
          <li key={`${event.occurred_at}-${index}`}>
            <span className={styles.muted}>
              {formatDateTime(event.occurred_at)} · {SOURCE_LABELS[event.source] ?? event.source}
            </span>
            <span>
              {event.from_status === event.to_status && event.reason
                ? (EVENT_REASON_LABELS[event.reason] ?? event.reason)
                : `${SUBSCRIPTION_LABELS[event.from_status ?? ''] ?? 'Criada'} → ${SUBSCRIPTION_LABELS[event.to_status]}`}
            </span>
            {event.reason &&
              event.from_status !== event.to_status &&
              EVENT_REASON_LABELS[event.reason] && (
                <small>{EVENT_REASON_LABELS[event.reason]}</small>
              )}
          </li>
        ))}
      </ol>
    </Card>
  )
}

function Payments({ subscription: s }: { subscription: AdminSubscriptionDetail }) {
  return (
    <Card title="Cobranças" titleId="subscription-payments-title">
      {s.transactions.length === 0 ? (
        <p className={styles.muted}>Nenhuma cobrança registrada pelo provedor.</p>
      ) : (
        <ol className={styles.timeline}>
          {s.transactions.map((transaction) => (
            <li key={transaction.id}>
              <span className={styles.muted}>{formatDateTime(transaction.occurred_at)}</span>
              <span>
                {TRANSACTION_LABELS[transaction.status] ?? transaction.status} ·{' '}
                {formatCurrency(transaction.amount)}
                {transaction.is_simulated && ' · simulada'}
              </span>
              {transaction.failure_reason && <small>{transaction.failure_reason}</small>}
              <small className={styles.mono}>{transaction.provider_reference}</small>
            </li>
          ))}
        </ol>
      )}
    </Card>
  )
}

function Webhooks({ subscription: s }: { subscription: AdminSubscriptionDetail }) {
  return (
    <Card title="Eventos do provedor" titleId="subscription-webhooks-title">
      {s.webhooks.length === 0 ? (
        <p className={styles.muted}>Nenhum evento recebido.</p>
      ) : (
        <ol className={styles.timeline}>
          {s.webhooks.map((webhook, index) => (
            <li key={`${webhook.received_at}-${index}`}>
              <span className={styles.muted}>{formatDateTime(webhook.received_at)}</span>
              <span>
                {EVENT_REASON_LABELS[webhook.event_type] ?? webhook.event_type} ·{' '}
                <span
                  className={`${styles.pill} ${webhook.status === 'failed' ? styles.pillBad : webhook.status === 'processed' ? styles.pillOk : styles.pillWarn}`}
                >
                  {WEBHOOK_LABELS[webhook.status] ?? webhook.status}
                </span>
              </span>
              {webhook.note && <small>{webhook.note}</small>}
            </li>
          ))}
        </ol>
      )}
    </Card>
  )
}
