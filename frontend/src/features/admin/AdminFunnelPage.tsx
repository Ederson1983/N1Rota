import { useCallback, useEffect, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Card } from '../../components/ui/Card'
import { FilterChips } from '../../components/ui/FilterChips'
import { Kpi } from '../../components/ui/Kpi'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { formatCurrency } from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { fetchAdminFunnel, type AdminFunnel } from './adminApi'
import { useAdminErrorHandler } from './AdminSessionContext'
import styles from './AdminPages.module.css'

const EVENT_LABELS: Record<string, string> = {
  purchase: 'Primeira assinatura paga',
  subscription_renewed: 'Renovação',
  payment_pending: 'Pagamento pendente',
  payment_declined: 'Pagamento recusado',
  duplicate_payment: 'Pagamento em duplicidade (revisar)',
  account_activated: 'Conta ativada',
}

const DISPATCH_LABELS: Record<string, string> = {
  pending: 'na fila',
  sent: 'enviados',
  failed: 'com erro',
  disabled: 'plataforma desligada',
  no_consent: 'sem consentimento',
}

const WINDOWS = [
  { value: '7', label: '7 dias' },
  { value: '30', label: '30 dias' },
  { value: '90', label: '90 dias' },
] as const

const dateTime = new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'short' })

/**
 * Aquisição e conversão: números calculados só a partir de eventos reais
 * registrados pelo funil. Dados do provedor simulado ficam separados.
 */
export function AdminFunnelPage() {
  const [days, setDays] = useState<'7' | '30' | '90'>('30')
  const [simulated, setSimulated] = useState(false)
  const loader = useCallback(
    (signal: AbortSignal) => fetchAdminFunnel(Number(days), simulated, signal),
    [days, simulated],
  )
  const resource = useApiResource(loader)
  const onError = useAdminErrorHandler()

  useEffect(() => {
    if (resource.error) onError(resource.error)
  }, [resource.error, onError])

  return (
    <>
      <PageHeader
        title="Aquisição"
        subtitle="Funil comercial: da página de vendas à assinatura ativa"
      />
      <div className={styles.stack}>
        <div className={styles.filters}>
          <FilterChips
            label="Período"
            options={[...WINDOWS]}
            value={days}
            allLabel="30 dias"
            onChange={(value) => setDays(value ?? '30')}
          />
          <FilterChips
            label="Origem dos dados"
            options={[{ value: 'sim', label: 'Testes (simulados)' }]}
            value={simulated ? 'sim' : null}
            allLabel="Reais"
            onChange={(value) => setSimulated(value === 'sim')}
          />
        </div>
        {resource.isLoading && <LoadingState />}
        {resource.error && <ErrorState error={resource.error} onRetry={resource.reload} />}
        {resource.data && <FunnelContent data={resource.data} />}
      </div>
    </>
  )
}

function FunnelContent({ data }: { data: AdminFunnel }) {
  const { cohort, events } = data
  const purchase = events.purchase
  const renewals = events.subscription_renewed
  const views = events.landing_view?.count ?? 0

  return (
    <>
      {data.simulated && (
        <Alert tone="warning">
          Exibindo contratações de TESTE (provedor simulado). Nenhum valor é real.
        </Alert>
      )}
      {!data.simulated && data.gateway?.simulated && (
        <Alert tone="info">
          Provedor simulado ativo: contratações deste ambiente aparecem só em “Testes (simulados)”.
        </Alert>
      )}
      <TrackingStatus tracking={data.tracking} />

      <div className={styles.kpis}>
        <Kpi
          label="Visitas medidas"
          value={String(views)}
          detail="só com consentimento de medição"
        />
        <Kpi
          label="Identificações"
          value={String(cohort.identified)}
          detail={`em ${data.window_days} dias`}
        />
        <Kpi
          label="Checkouts iniciados"
          value={String(cohort.checkout_started)}
          detail={rate(cohort.checkout_started, cohort.identified)}
        />
        <Kpi
          label="Pagamentos confirmados"
          value={String(cohort.paid)}
          detail={rate(cohort.paid, cohort.checkout_started)}
          tone="green"
        />
        <Kpi
          label="Contas ativadas"
          value={String(cohort.activated)}
          detail={rate(cohort.activated, cohort.paid)}
          tone="green"
        />
        <Kpi
          label="Receita de novas assinaturas"
          value={formatCurrency(purchase?.value ?? '0')}
          detail={`${purchase?.count ?? 0} compra(s)`}
          tone="amber"
        />
        <Kpi
          label="Renovações"
          value={formatCurrency(renewals?.value ?? '0')}
          detail={`${renewals?.count ?? 0} cobrança(s), fora da aquisição`}
        />
      </div>

      {cohort.identified === 0 ? (
        <Card>
          <EmptyState
            icon="report"
            title="Ainda não há dados no período"
            description="Os indicadores aparecem quando houver visitantes iniciando a contratação."
          />
        </Card>
      ) : (
        <div className={styles.columns}>
          <Card title="Abandono por etapa" titleId="funnel-dropoff-title">
            <ul className={styles.list}>
              <li>
                Identificaram e não abriram o pagamento:{' '}
                <strong>{cohort.identified - cohort.checkout_started}</strong>
              </li>
              <li>
                Abriram o pagamento e não pagaram:{' '}
                <strong>
                  {Math.max(0, cohort.checkout_started - cohort.paid - cohort.requires_review)}
                </strong>
              </li>
              <li>
                Pagaram e ainda não ativaram a conta:{' '}
                <strong>{cohort.paid - cohort.activated}</strong>
              </li>
              <li>
                Pagamentos pendentes: <strong>{cohort.pending}</strong> · recusados:{' '}
                <strong>{cohort.declined}</strong>
              </li>
              <li>
                Abandonados ou expirados: <strong>{cohort.abandoned_or_expired}</strong>
              </li>
              {cohort.requires_review > 0 && (
                <li>
                  Em revisão (pagamento extra): <strong>{cohort.requires_review}</strong>
                </li>
              )}
            </ul>
          </Card>

          <Card title="Conversões enviadas às plataformas" titleId="dispatch-title">
            {data.conversion_dispatches.length === 0 ? (
              <p className={styles.muted}>Nenhum evento de conversão no período.</p>
            ) : (
              <ul className={styles.list}>
                {data.conversion_dispatches.map((row) => (
                  <li key={`${row.platform}-${row.status}`}>
                    {row.platform === 'meta' ? 'Meta' : 'Google Ads'}: <strong>{row.count}</strong>{' '}
                    {DISPATCH_LABELS[row.status] ?? row.status}
                  </li>
                ))}
              </ul>
            )}
          </Card>
        </div>
      )}

      {data.by_source.length > 0 && (
        <Card title="Conversão por origem e campanha" titleId="sources-title">
          <div className={styles.tableWrap}>
            <table className={styles.table}>
              <thead>
                <tr>
                  <th scope="col">Origem</th>
                  <th scope="col">Campanha</th>
                  <th scope="col">Identificações</th>
                  <th scope="col">Checkouts</th>
                  <th scope="col">Compras</th>
                  <th scope="col">Receita</th>
                </tr>
              </thead>
              <tbody>
                {data.by_source.map((row) => (
                  <tr key={`${row.source}-${row.campaign}`}>
                    <td>{row.source}</td>
                    <td>{row.campaign}</td>
                    <td className="tabular">{row.identified}</td>
                    <td className="tabular">{row.checkout_started}</td>
                    <td className="tabular">
                      {row.purchases} <small>{rate(row.purchases, row.identified)}</small>
                    </td>
                    <td className="tabular">{formatCurrency(row.revenue)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      <Card title="Cadastros gratuitos por campanha" titleId="signups-title">
        {data.signups_by_source.length === 0 ? (
          <p className={styles.muted}>Nenhum cadastro no período.</p>
        ) : (
          <div className={styles.tableWrap}>
            <table className={styles.table}>
              <thead>
                <tr>
                  <th scope="col">Origem</th>
                  <th scope="col">Meio</th>
                  <th scope="col">Campanha</th>
                  <th scope="col">Cadastros</th>
                </tr>
              </thead>
              <tbody>
                {data.signups_by_source.map((row) => (
                  <tr key={`${row.source}-${row.medium}-${row.campaign}`}>
                    <td>{row.source}</td>
                    <td>{row.medium}</td>
                    <td>{row.campaign}</td>
                    <td className="tabular">{row.signups}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <p className={styles.muted}>
          Contagem sem identificar pessoas. A origem só chega quando o visitante aceita a medição no
          site ou entra por um link com UTM.
        </p>
      </Card>

      <Card title="Eventos financeiros recentes" titleId="financial-events-title">
        {data.recent_financial_events.length === 0 ? (
          <p className={styles.muted}>Nenhum evento financeiro no período.</p>
        ) : (
          <div className={styles.tableWrap}>
            <table className={styles.table}>
              <thead>
                <tr>
                  <th scope="col">Quando</th>
                  <th scope="col">Evento</th>
                  <th scope="col">Valor</th>
                  <th scope="col">Origem</th>
                </tr>
              </thead>
              <tbody>
                {data.recent_financial_events.map((row, index) => (
                  <tr key={`${row.occurred_at}-${index}`}>
                    <td>{dateTime.format(new Date(row.occurred_at))}</td>
                    <td>
                      {EVENT_LABELS[row.event] ?? row.event}
                      {row.is_simulated && <small> · simulado</small>}
                    </td>
                    <td className="tabular">
                      {row.value === null ? '—' : formatCurrency(row.value)}
                    </td>
                    <td>
                      {[row.utm_source, row.utm_campaign].filter(Boolean).join(' / ') || '(direto)'}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </>
  )
}

function TrackingStatus({ tracking }: { tracking: AdminFunnel['tracking'] }) {
  const items = [
    ['Meta Pixel', tracking.meta_pixel],
    ['Meta Conversions API', tracking.meta_capi],
    ['Google tag', tracking.google_tag],
    ['Google Ads (servidor)', tracking.google_server_upload],
  ] as const
  const active = items.filter(([, on]) => on).map(([name]) => name)

  return (
    <Alert tone="info">
      Mensuração de anúncios:{' '}
      {active.length === 0
        ? 'nenhuma integração ativa (credenciais não configuradas).'
        : `ativas — ${active.join(', ')}.`}{' '}
      Tags só carregam com consentimento de publicidade do visitante.
    </Alert>
  )
}

function rate(part: number, whole: number): string {
  return whole === 0 ? '—' : `${Math.round((part / whole) * 100)}%`
}
