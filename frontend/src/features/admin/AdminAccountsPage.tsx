import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { SelectField, TextField } from '../../components/ui/Field'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { fetchAccounts } from './adminApi'
import { useAdminErrorHandler } from './AdminSessionContext'
import { ACCOUNT_STATUS_LABELS, ORIGIN_LABELS, SUBSCRIPTION_LABELS, formatDate } from './labels'
import { Pagination } from './Pagination'
import styles from './AdminPages.module.css'

const STATUS_OPTIONS = [
  { value: '', label: 'Todas as situações' },
  ...Object.entries(ACCOUNT_STATUS_LABELS).map(([value, label]) => ({ value, label })),
]
const SUBSCRIPTION_OPTIONS = [
  { value: '', label: 'Todas as assinaturas' },
  ...Object.entries(SUBSCRIPTION_LABELS).map(([value, label]) => ({ value, label })),
]
const ORIGIN_OPTIONS = [
  { value: '', label: 'Todas as origens' },
  ...Object.entries(ORIGIN_LABELS).map(([value, label]) => ({ value, label })),
]

/** Clientes: identificação, situação, assinatura e origem (nunca os lançamentos financeiros). */
export function AdminAccountsPage() {
  const [params, setParams] = useSearchParams()
  const filters = {
    search: params.get('search') ?? undefined,
    status: params.get('status') ?? undefined,
    subscription: params.get('subscription') ?? undefined,
    origin: params.get('origin') ?? undefined,
    page: params.get('page') ?? undefined,
  }
  const key = params.toString()
  // eslint-disable-next-line react-hooks/exhaustive-deps -- os filtros derivam de "key"
  const loader = useCallback((signal: AbortSignal) => fetchAccounts(filters, signal), [key])
  const resource = useApiResource(loader)
  const onError = useAdminErrorHandler()
  const [search, setSearch] = useState(filters.search ?? '')

  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  function update(changes: Record<string, string>) {
    const next = new URLSearchParams(params)
    for (const [name, value] of Object.entries(changes)) {
      if (value === '') next.delete(name)
      else next.set(name, value)
    }
    if (!('page' in changes)) next.delete('page')
    setParams(next)
  }

  function submitSearch(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    update({ search: search.trim() })
  }

  return (
    <>
      <PageHeader
        title="Clientes"
        subtitle="Motoristas cadastrados, situação da conta, assinatura e origem da contratação"
      />
      <Card title="Filtros" titleId="filters-title">
        <form className={styles.filters} onSubmit={submitSearch} role="search">
          <TextField
            label="Nome ou e-mail"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
          />
          <SelectField
            label="Situação da conta"
            options={STATUS_OPTIONS}
            value={filters.status ?? ''}
            onChange={(value) => update({ status: value })}
          />
          <SelectField
            label="Assinatura"
            options={SUBSCRIPTION_OPTIONS}
            value={filters.subscription ?? ''}
            onChange={(value) => update({ subscription: value })}
          />
          <SelectField
            label="Origem"
            options={ORIGIN_OPTIONS}
            value={filters.origin ?? ''}
            onChange={(value) => update({ origin: value })}
          />
          <Button type="submit">Buscar</Button>
        </form>
      </Card>

      <section className={styles.section} aria-labelledby="accounts-title">
        <h2 id="accounts-title" className="visually-hidden">
          Resultado
        </h2>
        {resource.isLoading && <LoadingState />}
        {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
        {resource.data && resource.data.data.length === 0 && (
          <EmptyState
            icon="user"
            title="Nenhum cliente encontrado"
            description="Ajuste os filtros."
          />
        )}
        {resource.data && resource.data.data.length > 0 && (
          <>
            <p className={styles.count}>{resource.data.meta.total} cliente(s)</p>
            <div className={styles.tableWrap}>
              <table className={styles.table}>
                <thead>
                  <tr>
                    <th scope="col">Cliente</th>
                    <th scope="col">Situação</th>
                    <th scope="col">Assinatura</th>
                    <th scope="col">Vigência até</th>
                    <th scope="col">Origem</th>
                    <th scope="col">Cadastro</th>
                  </tr>
                </thead>
                <tbody>
                  {resource.data.data.map((account) => (
                    <tr key={account.id}>
                      <td>
                        <Link to={`/admin/clientes/${account.id}`}>{account.name}</Link>
                        <small>{account.email}</small>
                      </td>
                      <td>
                        {ACCOUNT_STATUS_LABELS[account.status]}
                        {!account.email_verified && <small>e-mail não confirmado</small>}
                        {account.open_privacy_requests > 0 && (
                          <small>
                            {account.open_privacy_requests} pedido(s) de privacidade em aberto
                          </small>
                        )}
                      </td>
                      <td>
                        {SUBSCRIPTION_LABELS[account.subscription.status]}
                        {account.subscription.plan_name && (
                          <small>{account.subscription.plan_name}</small>
                        )}
                        {account.subscription.cancel_at && (
                          <small>cancela em {formatDate(account.subscription.cancel_at)}</small>
                        )}
                        {account.subscription.is_simulated && <small>simulada</small>}
                      </td>
                      <td>{formatDate(account.subscription.current_period_end)}</td>
                      <td>
                        {ORIGIN_LABELS[account.origin.channel]}
                        {account.origin.utm_source && <small>{account.origin.utm_source}</small>}
                      </td>
                      <td>{formatDate(account.created_at)}</td>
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
    </>
  )
}
