import { useCallback, useState, type ReactNode } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type {
  BillingOverview,
  BillingPlan,
  BillingSubscription,
  BillingTransaction,
  SubscriptionStatus,
} from '../../lib/api/contracts'
import { formatCurrency } from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useAuthenticatedSession } from '../session/SessionContext'
import { fetchBilling, subscribe } from './billingApi'
import styles from './SubscriptionPage.module.css'

const STATUS_LABELS: Record<SubscriptionStatus, string> = {
  pending: 'Aguardando pagamento',
  active: 'Ativa',
  past_due: 'Pagamento pendente',
  suspended: 'Suspensa',
  canceled: 'Cancelada',
  expired: 'Encerrada',
}

const TRANSACTION_LABELS: Record<BillingTransaction['status'], string> = {
  pending: 'Em processamento',
  succeeded: 'Aprovado',
  failed: 'Recusado',
  refunded: 'Estornado',
}

const INTERVAL_LABELS: Record<BillingPlan['billing_interval'], string> = {
  month: 'por mês',
  year: 'por ano',
}

/** Assinatura: plano, situação, vigência e histórico, como informados pelo servidor. */
export function SubscriptionPage() {
  const loader = useCallback((signal: AbortSignal) => fetchBilling(signal), [])
  const [refreshToken, setRefreshToken] = useState(0)
  const resource = useApiResource(loader, refreshToken)

  return (
    <>
      <PageHeader title="Assinatura" subtitle="Plano, situação e vigência da sua conta" />
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {resource.data && (
        <BillingView data={resource.data} onChange={() => setRefreshToken((token) => token + 1)} />
      )}
    </>
  )
}

function BillingView({ data, onChange }: { data: BillingOverview; onChange: () => void }) {
  const { subscription } = data

  return (
    <div className={styles.stack}>
      {data.gateway.simulated && (
        <Alert tone="warning" title="Ambiente de simulação">
          Nenhum pagamento real é processado aqui. Planos, valores e transações desta tela são de
          teste.
        </Alert>
      )}
      <AccessCard data={data} />
      {subscription ? (
        <SubscriptionDetails subscription={subscription} />
      ) : (
        <PlanChooser data={data} onSubscribed={onChange} />
      )}
    </div>
  )
}

function AccessCard({ data }: { data: BillingOverview }) {
  const { access, subscription } = data

  return (
    <Card title="Situação" titleId="billing-status-title">
      <dl className={styles.facts}>
        <Fact label="Assinatura">
          {subscription ? (
            <span className={`${styles.status} ${styles[subscription.status]}`}>
              {STATUS_LABELS[subscription.status]}
            </span>
          ) : (
            'Nenhuma'
          )}
        </Fact>
        {subscription && <Fact label="Plano">{subscription.plan.name}</Fact>}
        {subscription && (
          <Fact label="Vigência">
            <Period subscription={subscription} />
          </Fact>
        )}
        <Fact label="Acesso aos módulos">
          {access.level === 'full' ? 'Completo' : 'Somente consulta e exportação'}
        </Fact>
      </dl>
      {!access.enforced && (
        <p className={styles.note}>
          A cobrança ainda não está habilitada: todos os módulos estão liberados.
        </p>
      )}
      {access.enforced && access.level === 'read_only' && (
        <Alert tone="info">
          Sem assinatura ativa você continua consultando, exportando, corrigindo e excluindo os seus
          dados. Novos lançamentos ficam disponíveis com a assinatura ativa.
        </Alert>
      )}
    </Card>
  )
}

function Period({ subscription }: { subscription: BillingSubscription }) {
  const { tenant } = useAuthenticatedSession()
  const { current_period_start: start, current_period_end: end } = subscription

  if (start === null || end === null) {
    return <>Ainda não informada pelo provedor</>
  }

  return (
    <>
      {formatDate(start, tenant.timezone)} a {formatDate(end, tenant.timezone)}
    </>
  )
}

function SubscriptionDetails({ subscription }: { subscription: BillingSubscription }) {
  const { tenant } = useAuthenticatedSession()

  return (
    <div className={styles.columns}>
      <Card title="Pagamentos" titleId="billing-payments-title">
        {subscription.transactions.length === 0 ? (
          <p className={styles.note}>Nenhum pagamento registrado pelo provedor.</p>
        ) : (
          <ul className={styles.list}>
            {subscription.transactions.map((transaction) => (
              <li key={transaction.id} className={styles.row}>
                <span>
                  {formatDate(transaction.occurred_at, tenant.timezone)} ·{' '}
                  {TRANSACTION_LABELS[transaction.status]}
                  {transaction.failure_reason && <small> — {transaction.failure_reason}</small>}
                </span>
                <span className={styles.amount}>
                  {formatCurrency(transaction.amount)}
                  {transaction.is_simulated && <span className={styles.simulated}>Simulada</span>}
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>
      <Card title="Histórico" titleId="billing-history-title">
        <ol className={styles.list}>
          {subscription.history.map((event, index) => (
            <li key={`${event.occurred_at}-${index}`} className={styles.row}>
              <span>{STATUS_LABELS[event.to_status]}</span>
              <span className={styles.muted}>{formatDate(event.occurred_at, tenant.timezone)}</span>
            </li>
          ))}
        </ol>
      </Card>
    </div>
  )
}

function PlanChooser({ data, onSubscribed }: { data: BillingOverview; onSubscribed: () => void }) {
  const { notify } = useToast()
  const [submitting, setSubmitting] = useState<string | null>(null)

  if (data.plans.length === 0) {
    return (
      <EmptyState
        icon="card"
        title="Nenhum plano disponível"
        description="Os planos do N1Rota ainda não foram publicados."
      />
    )
  }

  async function choose(plan: BillingPlan) {
    setSubmitting(plan.code)
    try {
      const created = await subscribe(plan.code)
      if (created.checkout_url) {
        // Pagamento na página hospedada do provedor; a ativação chega por webhook.
        window.location.assign(created.checkout_url)
        return
      }
      notify('Assinatura criada. Ela fica ativa quando o pagamento for confirmado.')
      onSubscribed()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível assinar.', 'error')
    } finally {
      setSubmitting(null)
    }
  }

  return (
    <Card title="Planos" titleId="billing-plans-title">
      <ul className={styles.list}>
        {data.plans.map((plan) => (
          <li key={plan.code} className={styles.plan}>
            <div>
              <p className={styles.planName}>{plan.name}</p>
              {plan.description && <p className={styles.muted}>{plan.description}</p>}
              <p className={styles.amount}>
                {formatCurrency(plan.price_amount)} {INTERVAL_LABELS[plan.billing_interval]}
              </p>
            </div>
            <Button
              disabled={!data.gateway.available}
              loading={submitting === plan.code}
              onClick={() => void choose(plan)}
            >
              {data.gateway.simulated ? 'Assinar (simulação)' : 'Assinar'}
            </Button>
          </li>
        ))}
      </ul>
      {!data.gateway.available && (
        <p className={styles.note}>A contratação ainda não está disponível.</p>
      )}
    </Card>
  )
}

function Fact({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div className={styles.fact}>
      <dt>{label}</dt>
      <dd>{children}</dd>
    </div>
  )
}

function formatDate(iso: string, timeZone: string): string {
  return new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeZone }).format(new Date(iso))
}
