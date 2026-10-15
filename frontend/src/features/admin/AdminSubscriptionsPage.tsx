import { useCallback, useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { SelectField, TextField } from '../../components/ui/Field'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { formatCurrency } from '../../lib/format'
import { fetchPlans, fetchSubscriptions } from './commercialApi'
import { ScopeNotice } from './AdminShared'
import { useAdminResource, useUrlFilters } from './adminHooks'
import { INTERVAL_LABELS, SUBSCRIPTION_LABELS, TRANSACTION_LABELS, formatDate } from './labels'
import { Pagination } from './Pagination'
import styles from './AdminPages.module.css'

const STATUS_OPTIONS = [
  { value: '', label: 'Todas as situações' },
  ...Object.entries(SUBSCRIPTION_LABELS)
    .filter(([value]) => value !== 'none')
    .map(([value, label]) => ({ value, label })),
]

/** Assinaturas de todos os clientes, com plano, valor contratado, vigência e último pagamento. */
export function AdminSubscriptionsPage() {
  const { filters, key, update } = useUrlFilters()
  const query = {
    status: filters.status,
    plano: filters.plano,
    simulados: filters.simulados,
    busca: filters.busca,
    page: filters.page,
  }
  // eslint-disable-next-line react-hooks/exhaustive-deps -- os filtros derivam de "key"
  const loader = useCallback((signal: AbortSignal) => fetchSubscriptions(query, signal), [key])
  const resource = useAdminResource(loader)
  const plansLoader = useCallback((signal: AbortSignal) => fetchPlans(signal), [])
  const plans = useAdminResource(plansLoader)
  const [search, setSearch] = useState(filters.busca ?? '')

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    update({ busca: search.trim() })
  }

  return (
    <>
      <PageHeader
        title="Assinaturas"
        subtitle="Situação, valores contratados, vigência e cobranças de cada cliente"
      />
      <div className={styles.stack}>
        <Card title="Filtros" titleId="subscription-filters-title">
          <form className={styles.filterGrid} onSubmit={submit} role="search">
            <TextField
              label="Cliente (nome ou e-mail)"
              value={search}
              onChange={(event) => setSearch(event.target.value)}
            />
            <SelectField
              label="Situação"
              options={STATUS_OPTIONS}
              value={filters.status ?? ''}
              onChange={(value) => update({ status: value })}
            />
            <SelectField
              label="Plano"
              options={[
                { value: '', label: 'Todos os planos' },
                ...(plans.data?.data ?? []).map((plan) => ({ value: plan.code, label: plan.name })),
              ]}
              value={filters.plano ?? ''}
              onChange={(value) => update({ plano: value })}
            />
            <SelectField
              label="Dados"
              options={[
                { value: '0', label: 'Reais' },
                { value: '1', label: 'Simulados (testes)' },
              ]}
              value={filters.simulados === '1' ? '1' : '0'}
              onChange={(value) => update({ simulados: value })}
            />
            <Button type="submit">Buscar</Button>
          </form>
        </Card>

        <ScopeNotice simulated={filters.simulados === '1'} />
        {resource.isLoading && <LoadingState />}
        {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
        {resource.data && resource.data.data.length === 0 && (
          <EmptyState
            icon="card"
            title="Nenhuma assinatura encontrada"
            description="Ajuste os filtros ou troque entre dados reais e simulados."
          />
        )}
        {resource.data && resource.data.data.length > 0 && (
          <section aria-labelledby="subscriptions-result-title">
            <h2 id="subscriptions-result-title" className="visually-hidden">
              Resultado
            </h2>
            <p className={styles.count}>{resource.data.meta.total} assinatura(s)</p>
            <div className={styles.tableWrap}>
              <table className={styles.table}>
                <thead>
                  <tr>
                    <th scope="col">Cliente</th>
                    <th scope="col">Plano e valor</th>
                    <th scope="col">Situação</th>
                    <th scope="col">Vigência</th>
                    <th scope="col">Último pagamento</th>
                  </tr>
                </thead>
                <tbody>
                  {resource.data.data.map((subscription) => (
                    <tr key={subscription.id}>
                      <td>
                        <Link to={`/admin/assinaturas/${subscription.id}`}>
                          {subscription.customer.name ?? 'Conta removida'}
                        </Link>
                        <small>{subscription.customer.email}</small>
                      </td>
                      <td>
                        {subscription.plan.name}
                        <small>
                          {formatCurrency(subscription.price_amount)}{' '}
                          {INTERVAL_LABELS[subscription.billing_interval]}
                          {subscription.is_simulated && ' · simulada'}
                        </small>
                      </td>
                      <td>
                        {SUBSCRIPTION_LABELS[subscription.status]}
                        {subscription.cancel_at && subscription.status !== 'canceled' && (
                          <small>cancela em {formatDate(subscription.cancel_at)}</small>
                        )}
                        {subscription.pending_payments > 0 && (
                          <small>{subscription.pending_payments} pagamento(s) pendente(s)</small>
                        )}
                      </td>
                      <td>
                        {formatDate(subscription.current_period_start)} a{' '}
                        {formatDate(subscription.current_period_end)}
                      </td>
                      <td>
                        {subscription.last_payment
                          ? (TRANSACTION_LABELS[subscription.last_payment.status] ??
                            subscription.last_payment.status)
                          : '—'}
                        {subscription.last_payment?.occurred_at && (
                          <small>{formatDate(subscription.last_payment.occurred_at)}</small>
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
              onChange={(page) => update({ page: String(page) })}
            />
          </section>
        )}
      </div>
    </>
  )
}
