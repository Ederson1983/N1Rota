import { useCallback } from 'react'
import { Link } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Card } from '../../components/ui/Card'
import { SelectField } from '../../components/ui/Field'
import { Kpi } from '../../components/ui/Kpi'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { formatCurrency } from '../../lib/format'
import { fetchFinance, fetchPlans } from './commercialApi'
import { PeriodFilterBar, ScopeNotice } from './AdminShared'
import { useAdminResource, useUrlFilters } from './adminHooks'
import { EVENT_REASON_LABELS, TRANSACTION_LABELS, formatDateTime, formatMonthLabel } from './labels'
import { Pagination } from './Pagination'
import styles from './AdminPages.module.css'

/** Financeiro SaaS: receita da NISSITECH com assinaturas (nunca os lançamentos dos motoristas). */
export function AdminFinancePage() {
  const { filters, key, update } = useUrlFilters()
  // eslint-disable-next-line react-hooks/exhaustive-deps -- os filtros derivam de "key"
  const loader = useCallback((signal: AbortSignal) => fetchFinance(filters, signal), [key])
  const resource = useAdminResource(loader)
  const plansLoader = useCallback((signal: AbortSignal) => fetchPlans(signal), [])
  const plans = useAdminResource(plansLoader)
  const report = resource.data?.data

  return (
    <>
      <PageHeader
        title="Financeiro"
        subtitle="Cobranças, recebimentos, estornos e eventos do provedor de pagamento"
      />
      <div className={styles.stack}>
        <PeriodFilterBar filters={filters} update={update} plans={plans.data?.data ?? []}>
          <SelectField
            label="Situação da cobrança"
            options={[
              { value: '', label: 'Todas' },
              ...Object.entries(TRANSACTION_LABELS).map(([value, label]) => ({ value, label })),
            ]}
            value={filters.status ?? ''}
            onChange={(value) => update({ status: value })}
          />
        </PeriodFilterBar>
        <ScopeNotice simulated={filters.simulados === '1'} />
        {resource.isLoading && <LoadingState />}
        {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
        {report && resource.data && (
          <>
            <div className={styles.kpiGrid}>
              <Kpi
                label="Recebido"
                value={formatCurrency(report.summary.received.amount)}
                tone="green"
                detail={`${report.summary.received.count} aprovada(s)`}
              />
              <Kpi
                label="Pendente"
                value={formatCurrency(report.summary.pending.amount)}
                tone="amber"
                detail={`${report.summary.pending.count} cobrança(s)`}
              />
              <Kpi
                label="Recusado"
                value={formatCurrency(report.summary.declined.amount)}
                tone="red"
                detail={`${report.summary.declined.count} cobrança(s)`}
              />
              <Kpi
                label="Estornado"
                value={formatCurrency(report.summary.refunded.amount)}
                tone="neutral"
                detail={`${report.summary.refunded.count} estorno(s)`}
              />
              <Kpi
                label="Líquido de estornos"
                value={formatCurrency(report.summary.net_received)}
                tone="blue"
                detail={`${report.summary.charges_count} cobrança(s) emitida(s)`}
              />
            </div>

            <div className={styles.columns}>
              <Card title="Receita por plano" titleId="finance-plan-title">
                {report.by_plan.length === 0 ? (
                  <p className={styles.muted}>Sem cobranças no período.</p>
                ) : (
                  <dl className={styles.lines}>
                    {report.by_plan.map((row) => (
                      <div key={row.plan_code} className={styles.line}>
                        <dt>
                          {row.plan_name} ({row.paid_count})
                        </dt>
                        <dd>
                          {formatCurrency(row.paid_amount)}
                          {row.refunded_amount !== '0.00' &&
                            ` · −${formatCurrency(row.refunded_amount)}`}
                        </dd>
                      </div>
                    ))}
                  </dl>
                )}
              </Card>
              <Card title="Receita por mês" titleId="finance-month-title">
                {report.by_month.length === 0 ? (
                  <p className={styles.muted}>Sem cobranças no período.</p>
                ) : (
                  <dl className={styles.lines}>
                    {report.by_month.map((row) => (
                      <div key={row.month} className={styles.line}>
                        <dt>{formatMonthLabel(row.month)}</dt>
                        <dd>
                          {formatCurrency(row.paid_amount)}
                          {row.failed_count > 0 && ` · ${row.failed_count} recusa(s)`}
                        </dd>
                      </div>
                    ))}
                  </dl>
                )}
              </Card>
            </div>

            <section aria-labelledby="finance-transactions-title">
              <h2 id="finance-transactions-title" className={styles.sectionTitle}>
                Cobranças ({resource.data.meta.total})
              </h2>
              {report.transactions.length === 0 ? (
                <EmptyState
                  icon="card"
                  title="Nenhuma cobrança"
                  description="Nenhuma cobrança no período e filtros escolhidos."
                />
              ) : (
                <>
                  <div className={styles.tableWrap}>
                    <table className={styles.table}>
                      <thead>
                        <tr>
                          <th scope="col">Data</th>
                          <th scope="col">Cliente</th>
                          <th scope="col">Valor</th>
                          <th scope="col">Situação</th>
                          <th scope="col">Provedor</th>
                        </tr>
                      </thead>
                      <tbody>
                        {report.transactions.map((row) => (
                          <tr key={row.id}>
                            <td>{formatDateTime(row.occurred_at)}</td>
                            <td>
                              <Link to={`/admin/assinaturas/${row.subscription_id}`}>
                                {row.customer_name ?? 'Conta removida'}
                              </Link>
                              <small>{row.plan_code}</small>
                            </td>
                            <td>{formatCurrency(row.amount)}</td>
                            <td>
                              {TRANSACTION_LABELS[row.status] ?? row.status}
                              {row.failure_reason && <small>{row.failure_reason}</small>}
                            </td>
                            <td>
                              {row.provider}
                              {row.is_simulated && <small>simulado</small>}
                              <small className={styles.mono}>{row.provider_reference}</small>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                  <Pagination
                    page={resource.data.meta.current_page}
                    lastPage={resource.data.meta.last_page}
                    onChange={(page) => update({ page: String(page) })}
                  />
                </>
              )}
            </section>

            <Card title="Conciliação" titleId="finance-reconciliation-title">
              {report.reconciliation.length === 0 ? (
                <p className={styles.muted}>
                  Nenhuma divergência entre assinaturas, cobranças e eventos.
                </p>
              ) : (
                <ol className={styles.timeline}>
                  {report.reconciliation.map((item, index) => (
                    <li key={`${item.code}-${item.subscription_id ?? index}-${index}`}>
                      <span>
                        <span className={`${styles.pill} ${styles.pillBad}`}>{item.label}</span>
                      </span>
                      <span>{item.detail}</span>
                      {item.subscription_id && (
                        <Link to={`/admin/assinaturas/${item.subscription_id}`}>
                          Abrir assinatura
                        </Link>
                      )}
                    </li>
                  ))}
                </ol>
              )}
              <p className={styles.muted}>
                A conciliação aponta divergências; correções passam pelo provedor e pela assinatura.
              </p>
            </Card>

            <Card title="Eventos do provedor com atenção" titleId="finance-webhooks-title">
              {report.webhook_issues.length === 0 ? (
                <p className={styles.muted}>
                  Nenhum evento com falha, ignorado ou pendente no período.
                </p>
              ) : (
                <ol className={styles.timeline}>
                  {report.webhook_issues.map((issue) => (
                    <li key={issue.id}>
                      <span className={styles.muted}>
                        {formatDateTime(issue.received_at)} · {issue.provider}
                      </span>
                      <span>
                        {EVENT_REASON_LABELS[issue.event_type] ?? issue.event_type} · {issue.status}
                      </span>
                      {issue.note && <small>{issue.note}</small>}
                    </li>
                  ))}
                </ol>
              )}
            </Card>
          </>
        )}
      </div>
    </>
  )
}
