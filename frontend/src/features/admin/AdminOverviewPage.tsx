import { useCallback } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { Kpi } from '../../components/ui/Kpi'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { formatCurrency } from '../../lib/format'
import { fetchOverview, fetchPlans, type CommercialOverview } from './commercialApi'
import { PeriodFilterBar, ScopeNotice } from './AdminShared'
import { useAdminResource, useUrlFilters } from './adminHooks'
import {
  SUBSCRIPTION_LABELS,
  formatDate,
  formatMonthAxis,
  formatMonthLabel,
  formatPercent,
} from './labels'
import styles from './AdminPages.module.css'

/** Visão executiva: clientes, MRR, churn, receita, conversão e alertas — só dados registrados. */
export function AdminOverviewPage() {
  const { filters, key, update } = useUrlFilters()
  // eslint-disable-next-line react-hooks/exhaustive-deps -- os filtros derivam de "key"
  const loader = useCallback((signal: AbortSignal) => fetchOverview(filters, signal), [key])
  const overview = useAdminResource(loader)
  const plansLoader = useCallback((signal: AbortSignal) => fetchPlans(signal), [])
  const plans = useAdminResource(plansLoader)

  return (
    <>
      <PageHeader
        title="Visão geral"
        subtitle="Clientes, receita recorrente e saúde da base de assinantes"
      />
      <div className={styles.stack}>
        <PeriodFilterBar filters={filters} update={update} plans={plans.data?.data ?? []} />
        {overview.isLoading && <LoadingState label="Calculando indicadores…" />}
        {overview.error && <ErrorState error={overview.error} onRetry={overview.reload} />}
        {overview.data && <OverviewContent data={overview.data} />}
      </div>
    </>
  )
}

function OverviewContent({ data }: { data: CommercialOverview }) {
  const { customers, mrr, churn, revenue, conversion } = data
  const active = customers.subscribers_by_status.active + customers.subscribers_by_status.past_due
  const max = Math.max(...mrr.evolution.map((point) => Number(point.mrr)), 1)

  return (
    <>
      <ScopeNotice simulated={data.filters.simulated} />
      <p className={styles.muted}>
        Período: {formatDate(`${data.filters.from}T12:00:00`)} a{' '}
        {formatDate(`${data.filters.to}T12:00:00`)}
        {data.gateway === null && ' · nenhum provedor de pagamento configurado'}
        {!data.billing_enforced && ' · cobrança ainda não exigida dos motoristas'}
      </p>

      {data.alerts.length > 0 && (
        <div className={styles.alerts}>
          {data.alerts.map((alert) => (
            <Alert key={alert.code} tone={alert.level}>
              {alert.message}
            </Alert>
          ))}
        </div>
      )}

      <div className={styles.kpiGrid}>
        <Kpi
          label="MRR atual"
          value={formatCurrency(mrr.current)}
          tone="amber"
          detail="receita recorrente mensal"
        />
        <Kpi
          label="Assinantes pagantes"
          value={String(active)}
          tone="green"
          detail={`${customers.accounts} contas cadastradas`}
        />
        <Kpi
          label="Ativos agora"
          value={String(data.activity.active_now)}
          tone="blue"
          detail="uso nos últimos 5 min (não é presença em tempo real)"
        />
        <Kpi
          label="Ativos hoje"
          value={String(data.activity.active_today)}
          tone="blue"
          detail="motoristas desde 00h (Brasília)"
        />
        <Kpi
          label="Recebido no período"
          value={formatCurrency(revenue.received.amount)}
          tone="green"
          detail={`${revenue.received.count} cobrança(s) aprovada(s)`}
        />
        <Kpi
          label="Pendente"
          value={formatCurrency(revenue.pending.amount)}
          tone="amber"
          detail={`${revenue.pending.count} cobrança(s)`}
        />
        <Kpi
          label="Churn de clientes"
          value={formatPercent(churn.customer_rate)}
          tone="red"
          detail={`${customers.paying_at_start} pagantes no início`}
        />
        <Kpi
          label="Churn de receita"
          value={formatPercent(churn.gross_revenue_rate)}
          tone="red"
          detail={`líquido ${formatPercent(churn.net_revenue_rate)}`}
        />
        <Kpi
          label="Conversão"
          value={formatPercent(conversion.rate)}
          tone="blue"
          detail={`${conversion.paid} de ${conversion.identified} interessados`}
        />
        <Kpi
          label="Cancelamentos"
          value={String(customers.cancellations_effective)}
          tone="neutral"
          detail={`${customers.cancellations_requested} solicitado(s)`}
        />
      </div>

      <div className={styles.columns}>
        <Card title="Evolução do MRR (12 meses)" titleId="mrr-evolution-title">
          <div
            className={styles.chart}
            role="img"
            aria-label={`MRR por mês: ${mrr.evolution.map((p) => `${formatMonthLabel(p.month)} ${formatCurrency(p.mrr)}`).join(', ')}`}
          >
            {mrr.evolution.map((point) => (
              <div
                key={point.month}
                className={styles.bar}
                title={`${formatMonthLabel(point.month)}: ${formatCurrency(point.mrr)}`}
              >
                <div
                  className={styles.barFill}
                  style={{ height: `${(Number(point.mrr) / max) * 100}%` }}
                />
                <span className={styles.barLabel}>{formatMonthAxis(point.month)}</span>
              </div>
            ))}
          </div>
        </Card>

        <Card title="Movimentação do MRR no período" titleId="mrr-movement-title">
          <dl className={styles.lines}>
            <Line label="MRR no início" value={formatCurrency(mrr.start)} />
            <Line
              label={`Novos (${customers.new_subscribers})`}
              value={`+ ${formatCurrency(mrr.movement.new)}`}
            />
            <Line
              label={`Reativações (${customers.reactivated})`}
              value={`+ ${formatCurrency(mrr.movement.reactivation)}`}
            />
            <Line
              label="Expansão (upgrade)"
              value={`+ ${formatCurrency(mrr.movement.expansion)}`}
            />
            <Line
              label="Contração (downgrade)"
              value={`− ${formatCurrency(mrr.movement.contraction)}`}
            />
            <Line
              label="Perdido (cancelados/suspensos)"
              value={`− ${formatCurrency(mrr.movement.churned)}`}
            />
            <Line label="MRR no fim" value={formatCurrency(mrr.end)} />
          </dl>
        </Card>
      </div>

      <div className={styles.columns}>
        <Card title="Assinaturas por situação" titleId="status-title">
          <dl className={styles.lines}>
            {Object.entries(customers.subscribers_by_status).map(([status, total]) => (
              <Line
                key={status}
                label={SUBSCRIPTION_LABELS[status] ?? status}
                value={String(total)}
              />
            ))}
          </dl>
        </Card>
        <Card title="Receita no período" titleId="revenue-title">
          <dl className={styles.lines}>
            <Line label={`Cobranças emitidas`} value={String(revenue.charges_count)} />
            <Line
              label={`Aprovadas (${revenue.received.count})`}
              value={formatCurrency(revenue.received.amount)}
            />
            <Line
              label={`Pendentes (${revenue.pending.count})`}
              value={formatCurrency(revenue.pending.amount)}
            />
            <Line
              label={`Recusadas (${revenue.declined.count})`}
              value={formatCurrency(revenue.declined.amount)}
            />
            <Line
              label={`Estornadas (${revenue.refunded.count})`}
              value={formatCurrency(revenue.refunded.amount)}
            />
            <Line
              label="Recebido líquido de estornos"
              value={formatCurrency(revenue.net_received)}
            />
          </dl>
        </Card>
      </div>

      <details className={styles.definitions}>
        <summary>Como os indicadores são calculados</summary>
        <ul>
          <li>
            MRR: soma do valor mensal das assinaturas ativas ou com pagamento pendente (plano anual
            ÷ 12). Aguardando o 1º pagamento, suspensas, canceladas e estornos não entram.
          </li>
          <li>
            Movimentação: compara o MRR de cada cliente no início e no fim do período (novo,
            reativação, expansão, contração, perdido).
          </li>
          <li>
            Churn de clientes: pagantes no início que não pagam mais no fim ÷ pagantes no início.
            Novos do período não entram na base.
          </li>
          <li>
            Churn de receita bruto: (perdido + contração) ÷ MRR no início. Líquido: desconta a
            expansão (pode ser negativo).
          </li>
          <li>
            Sem base de cálculo, a taxa aparece como “—”. Conversão: interessados identificados na
            contratação que pagaram.
          </li>
          <li>Dados reais e simulados nunca são somados.</li>
        </ul>
      </details>
    </>
  )
}

function Line({ label, value }: { label: string; value: string }) {
  return (
    <div className={styles.line}>
      <dt>{label}</dt>
      <dd>{value}</dd>
    </div>
  )
}
