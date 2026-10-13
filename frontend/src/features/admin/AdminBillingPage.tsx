import { useCallback, useEffect } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { Kpi } from '../../components/ui/Kpi'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { formatCurrency } from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { fetchAdminBilling } from './adminApi'
import { useAdminErrorHandler } from './AdminSessionContext'
import { ACCOUNT_STATUS_LABELS, SUBSCRIPTION_LABELS } from './labels'
import styles from './AdminPages.module.css'

const PLAN_STATUS = { draft: 'Rascunho', active: 'Ofertado', retired: 'Encerrado' } as const

/** Indicadores de cobrança. Dados simulados nunca entram nos totais. */
export function AdminBillingPage() {
  const loader = useCallback((signal: AbortSignal) => fetchAdminBilling(signal), [])
  const resource = useApiResource(loader)
  const onError = useAdminErrorHandler()

  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  const data = resource.data

  return (
    <>
      <PageHeader title="Cobrança" subtitle="Assinaturas, pagamentos e planos" />
      {resource.isLoading && <LoadingState />}
      {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
      {data && (
        <div className={styles.stack}>
          {!data.billing_enforced && (
            <Alert tone="info">Cobrança não habilitada: todas as contas têm acesso completo.</Alert>
          )}
          {data.gateway === null ? (
            <Alert tone="info">Nenhum provedor de pagamento configurado.</Alert>
          ) : (
            data.gateway.simulated && (
              <Alert tone="warning">Provedor de simulação ativo: nenhum pagamento é real.</Alert>
            )
          )}

          <div className={styles.kpis}>
            <Kpi label="Contas" value={String(data.indicators.accounts)} />
            <Kpi
              label={`Pagamentos aprovados (${data.window_days} dias)`}
              value={String(data.indicators.payments_since.succeeded_count)}
              tone="green"
            />
            <Kpi
              label={`Valor aprovado (${data.window_days} dias)`}
              value={formatCurrency(data.indicators.payments_since.succeeded_amount)}
              tone="green"
            />
            <Kpi
              label={`Pagamentos recusados (${data.window_days} dias)`}
              value={String(data.indicators.payments_since.failed_count)}
              tone="red"
            />
          </div>

          <div className={styles.columns}>
            <Card title="Assinaturas reais por situação" titleId="subs-title">
              <Breakdown
                values={data.indicators.subscriptions_by_status}
                labels={SUBSCRIPTION_LABELS}
              />
              <p className={styles.muted}>
                Simuladas (fora dos totais): {data.indicators.simulated_subscriptions}{' '}
                assinatura(s), {data.indicators.simulated_payments_since} pagamento(s).
              </p>
            </Card>
            <Card title="Contas por situação" titleId="accounts-status-title">
              <Breakdown
                values={data.indicators.accounts_by_status}
                labels={ACCOUNT_STATUS_LABELS}
              />
            </Card>
          </div>

          <Card title="Planos" titleId="plans-title">
            {data.plans.length === 0 ? (
              <p className={styles.muted}>Nenhum plano cadastrado.</p>
            ) : (
              <ul className={styles.list}>
                {data.plans.map((plan) => (
                  <li key={plan.code}>
                    <strong>{plan.name}</strong> ({plan.code}) · {formatCurrency(plan.price_amount)}
                    /{plan.billing_interval === 'month' ? 'mês' : 'ano'} ·{' '}
                    {PLAN_STATUS[plan.status]}
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      )}
    </>
  )
}

function Breakdown({
  values,
  labels,
}: {
  values: Record<string, number>
  labels: Record<string, string>
}) {
  const entries = Object.entries(values)
  if (entries.length === 0) return <p className={styles.muted}>Nenhum registro.</p>

  return (
    <dl className={styles.facts}>
      {entries.map(([key, total]) => (
        <div key={key}>
          <dt>{labels[key] ?? key}</dt>
          <dd>{total}</dd>
        </div>
      ))}
    </dl>
  )
}
