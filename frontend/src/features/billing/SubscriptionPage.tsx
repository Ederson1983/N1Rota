import { useCallback, useState, type ReactNode } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { TextField } from '../../components/ui/Field'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type {
  BillingOverview,
  BillingPaymentMethod,
  BillingPixCode,
  BillingPlan,
  BillingSubscription,
  BillingTransaction,
  SubscriptionStatus,
} from '../../lib/api/contracts'
import { formatCurrency } from '../../lib/format'
import { SUPPORT_EMAIL, SUPPORT_WHATSAPP_URL, supportMailto } from '../../lib/support'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useAuthenticatedSession } from '../session/SessionContext'
import {
  cancelSubscription,
  fetchBilling,
  fetchPixCode,
  revokeCancellation,
  subscribe,
  withdrawSubscription,
} from './billingApi'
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

const PERIODICITY_LABELS: Record<BillingPlan['billing_interval'], string> = {
  month: 'Mensal',
  year: 'Anual',
}

const MILESTONE_LABELS: Record<
  NonNullable<BillingSubscription['history'][number]['reason']>,
  string
> = {
  cancel_requested: 'Cancelamento solicitado',
  cancel_revoked: 'Cancelamento desfeito',
  withdrawal: 'Desistência (direito de arrependimento)',
  account_deletion: 'Encerrada pela exclusão da conta',
}

const KIND_LABELS: Record<NonNullable<BillingTransaction['kind']>, string> = {
  first_payment: 'Contratação',
  renewal: 'Renovação',
  charge: 'Cobrança',
}

/** Assinatura: plano, situação, vigência e histórico, como informados pelo servidor. */
export function SubscriptionPage() {
  const loader = useCallback((signal: AbortSignal) => fetchBilling(signal), [])
  const [refreshToken, setRefreshToken] = useState(0)
  const resource = useApiResource(loader, refreshToken)

  return (
    <>
      <PageHeader
        title="Assinatura"
        subtitle={
          resource.data && isFreePhase(resource.data)
            ? 'Situação do seu acesso ao N1Rota'
            : 'Plano, pagamentos e cancelamento da sua conta'
        }
      />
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
        <>
          <ContractCard subscription={subscription} onChange={onChange} />
          {subscription.payment_method === 'pix' &&
            subscription.transactions.some((transaction) => transaction.status === 'pending') && (
              <PixCodeCard />
            )}
          <SubscriptionDetails subscription={subscription} />
        </>
      ) : isFreePhase(data) ? (
        <FreePhaseCard data={data} />
      ) : (
        <PlanChooser data={data} onSubscribed={onChange} />
      )}
    </div>
  )
}

/** Código Pix da cobrança pendente. Gerar o código não confirma o pagamento. */
function PixCodeCard() {
  const [code, setCode] = useState<BillingPixCode | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [loading, setLoading] = useState(false)

  async function load() {
    setLoading(true)
    setError(null)
    try {
      setCode(await fetchPixCode())
    } catch (caught) {
      setError(caught instanceof ApiError ? caught.message : 'Não foi possível obter o código Pix.')
    } finally {
      setLoading(false)
    }
  }

  return (
    <Card title="Pagamento por Pix" titleId="billing-pix-title">
      {code === null ? (
        <Button variant="ghost" loading={loading} onClick={() => void load()}>
          Ver código Pix da cobrança
        </Button>
      ) : (
        <div className={styles.pix}>
          <img src={`data:image/png;base64,${code.encoded_image}`} alt="QR Code Pix da cobrança" />
          <p>
            Valor: <strong>{formatCurrency(code.amount)}</strong>
          </p>
          <TextField label="Pix copia e cola" readOnly value={code.payload} />
          <p className={styles.muted}>
            O pagamento só é confirmado quando o provedor avisar o N1Rota. Isso pode levar alguns
            minutos.
          </p>
        </div>
      )}
      {error && <Alert tone="danger">{error}</Alert>}
    </Card>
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

function ContractCard({
  subscription,
  onChange,
}: {
  subscription: BillingSubscription
  onChange: () => void
}) {
  const { tenant } = useAuthenticatedSession()
  const { notify } = useToast()
  const [confirming, setConfirming] = useState(false)
  const [withdrawing, setWithdrawing] = useState(false)
  const [busy, setBusy] = useState(false)
  const { contract, cancellation, actions } = subscription
  const date = (iso: string | null) => (iso ? formatDate(iso, tenant.timezone) : '—')
  const scheduled = cancellation.requested_at !== null && subscription.status !== 'canceled'

  async function run(action: () => Promise<unknown>, message: string) {
    setBusy(true)
    try {
      await action()
      notify(message)
      setConfirming(false)
      setWithdrawing(false)
      onChange()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível concluir.', 'error')
    } finally {
      setBusy(false)
    }
  }

  return (
    <Card title="Contrato" titleId="billing-contract-title">
      <dl className={styles.facts}>
        <Fact label="Valor contratado">
          {formatCurrency(contract.price_amount)} {INTERVAL_LABELS[contract.billing_interval]}
        </Fact>
        <Fact label="Periodicidade">{PERIODICITY_LABELS[contract.billing_interval]}</Fact>
        <Fact label="Contratada em">{date(contract.contracted_at)}</Fact>
        <Fact label="Início do período">{date(subscription.current_period_start)}</Fact>
        <Fact label="Próxima cobrança">
          {subscription.next_charge_at
            ? date(subscription.next_charge_at)
            : scheduled || subscription.status === 'canceled'
              ? 'Nenhuma (cancelamento solicitado)'
              : 'Não informada pelo provedor'}
        </Fact>
        <Fact label="Renovação">
          {scheduled
            ? `Não será renovada. Acesso até ${date(cancellation.effective_at)}`
            : subscription.status === 'active'
              ? 'Automática ao fim de cada período'
              : '—'}
        </Fact>
        <Fact label="Condições aceitas">
          {contract.document
            ? `${contract.document.title} — versão ${contract.document.version}`
            : 'Contratada antes da publicação do Contrato de Assinatura'}
        </Fact>
      </dl>

      {scheduled && (
        <Alert tone="info" title="Cancelamento solicitado">
          Pedido em {date(cancellation.requested_at)}
          {cancellation.source === 'admin' ? ' pela equipe N1Rota' : ''}. Você mantém o acesso
          completo até {date(cancellation.effective_at)}; depois disso seus dados continuam
          disponíveis para consulta e exportação.
        </Alert>
      )}

      <div className={styles.actions}>
        {actions.can_cancel && (
          <Button variant="subtle" disabled={busy} onClick={() => setConfirming(true)}>
            Cancelar assinatura
          </Button>
        )}
        {actions.can_revoke_cancellation && (
          <Button
            variant="ghost"
            loading={busy}
            onClick={() =>
              void run(revokeCancellation, 'Cancelamento desfeito. A assinatura segue ativa.')
            }
          >
            Desfazer cancelamento
          </Button>
        )}
        {actions.can_withdraw && (
          <Button variant="subtle" disabled={busy} onClick={() => setWithdrawing(true)}>
            Desistir da contratação
          </Button>
        )}
        <a className={styles.link} href={supportMailto('Assinatura N1Rota')}>
          Falar com o suporte
        </a>
      </div>

      <ul className={styles.pending}>
        <li>
          Troca de plano e de forma de pagamento: disponíveis quando o pagamento online for
          integrado. Até lá, fale com o suporte pelo e-mail {SUPPORT_EMAIL} ou pelo{' '}
          <a href={SUPPORT_WHATSAPP_URL} target="_blank" rel="noopener noreferrer">
            WhatsApp
          </a>
          .
        </li>
        <li>As condições contratadas não mudam se o catálogo de planos for alterado.</li>
      </ul>

      <ConfirmDialog
        open={confirming}
        title="Cancelar a assinatura?"
        description={
          subscription.status === 'active' && subscription.current_period_end
            ? `Não haverá nova cobrança. Você mantém o acesso completo até ${date(subscription.current_period_end)} e pode desfazer o pedido até lá.`
            : 'Como não há período pago em andamento, a assinatura será encerrada agora. Seus dados continuam disponíveis para consulta e exportação.'
        }
        confirmLabel="Cancelar assinatura"
        busy={busy}
        onConfirm={() => void run(cancelSubscription, 'Cancelamento registrado.')}
        onCancel={() => setConfirming(false)}
      />
      <ConfirmDialog
        open={withdrawing}
        title="Desistir da contratação?"
        description={`Direito de arrependimento (CDC, art. 49), válido até ${date(actions.withdrawal_until)}. A assinatura é encerrada agora e o estorno do pagamento é pedido ao provedor; ele aparece aqui quando o provedor confirmar.`}
        confirmLabel="Desistir e pedir estorno"
        busy={busy}
        onConfirm={() =>
          void run(
            withdrawSubscription,
            'Desistência registrada. O estorno foi pedido ao provedor.',
          )
        }
        onCancel={() => setWithdrawing(false)}
      />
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
          <p className={styles.note}>
            Nenhum pagamento registrado pelo provedor. Pagamentos pendentes ou recusados aparecem
            aqui assim que o provedor informar.
          </p>
        ) : (
          <ul className={styles.list}>
            {subscription.transactions.map((transaction) => (
              <li key={transaction.id} className={styles.row}>
                <span>
                  {formatDate(transaction.occurred_at, tenant.timezone)} ·{' '}
                  {transaction.kind && `${KIND_LABELS[transaction.kind]} · `}
                  {transaction.is_simulated && transaction.status === 'succeeded'
                    ? 'Aprovado na simulação'
                    : TRANSACTION_LABELS[transaction.status]}
                  {transaction.failure_reason && <small> — {transaction.failure_reason}</small>}
                </span>
                <span className={styles.amount}>
                  {formatCurrency(transaction.amount)}
                  {transaction.is_simulated && (
                    <span className={styles.simulated}>Simulada — sem cobrança real</span>
                  )}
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
              <span>
                {event.reason ? MILESTONE_LABELS[event.reason] : STATUS_LABELS[event.to_status]}
                {event.source === 'admin' && (
                  <small className={styles.muted}> · equipe N1Rota</small>
                )}
              </span>
              <span className={styles.muted}>{formatDate(event.occurred_at, tenant.timezone)}</span>
            </li>
          ))}
        </ol>
      </Card>
    </div>
  )
}

/**
 * Fase gratuita: sem provedor de pagamento habilitado ou sem plano comercial
 * ativo. Nenhuma contratação é oferecida; o preço, se houver plano, é só previsto.
 */
const PAYMENT_METHOD_LABELS: Record<BillingPaymentMethod, string> = {
  credit_card: 'Cartão de crédito (cobrança automática todo mês)',
  pix: 'Pix (você paga a cobrança de cada mês)',
}

function isFreePhase(data: BillingOverview): boolean {
  return data.subscription === null && (!data.gateway.available || data.plans.length === 0)
}

function FreePhaseCard({ data }: { data: BillingOverview }) {
  const plan = data.plans[0]

  return (
    <Card title="Acesso gratuito nesta fase de lançamento" titleId="billing-free-title">
      <p className={styles.freeText}>
        O N1Rota está disponível gratuitamente durante esta fase de lançamento. Nenhuma cobrança
        está sendo realizada no momento, e não pedimos dados de pagamento.
      </p>
      {plan && (
        <p className={styles.muted}>
          Valor previsto da assinatura mensal futura:{' '}
          <strong>
            {formatCurrency(plan.price_amount)} {INTERVAL_LABELS[plan.billing_interval]}
          </strong>
          , sujeito à confirmação comercial.
        </p>
      )}
      <p className={styles.muted}>
        A contratação de assinaturas será disponibilizada posteriormente e só acontecerá se você
        decidir assinar.
      </p>
    </Card>
  )
}

function PlanChooser({ data, onSubscribed }: { data: BillingOverview; onSubscribed: () => void }) {
  const { notify } = useToast()
  const [submitting, setSubmitting] = useState<string | null>(null)
  const [accepted, setAccepted] = useState(false)
  const methods = data.gateway.payment_methods
  const [method, setMethod] = useState<BillingPaymentMethod | null>(methods[0] ?? null)
  const [document, setDocument] = useState('')
  const documentDigits = document.replace(/\D/g, '')
  const documentOk = !data.gateway.requires_document || /^(\d{11}|\d{14})$/.test(documentDigits)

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
      const created = await subscribe(
        plan.code,
        accepted,
        data.gateway.requires_document
          ? { payment_method: method ?? undefined, document: documentDigits }
          : {},
      )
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
              disabled={!data.gateway.available || !accepted || !documentOk}
              loading={submitting === plan.code}
              onClick={() => void choose(plan)}
            >
              {data.gateway.simulated ? 'Assinar (simulação)' : 'Assinar'}
            </Button>
          </li>
        ))}
      </ul>
      {methods.length > 0 && (
        <fieldset className={styles.methods}>
          <legend>Forma de pagamento</legend>
          {methods.map((value) => (
            <label key={value} className={styles.method}>
              <input
                type="radio"
                name="billing-method"
                value={value}
                checked={method === value}
                onChange={() => setMethod(value)}
              />
              {PAYMENT_METHOD_LABELS[value]}
            </label>
          ))}
        </fieldset>
      )}
      {data.gateway.requires_document && (
        <TextField
          label="CPF ou CNPJ do pagador"
          inputMode="numeric"
          autoComplete="off"
          hint="Exigido pelo provedor de pagamento. Vai direto para ele; o N1Rota não guarda."
          value={document}
          onChange={(event) => setDocument(event.target.value)}
        />
      )}
      <div className={styles.terms}>
        <input
          id="billing-accept-terms"
          type="checkbox"
          checked={accepted}
          onChange={(event) => setAccepted(event.target.checked)}
        />
        <label htmlFor="billing-accept-terms">
          Li e aceito os{' '}
          <a href="/documentos/terms_of_use" target="_blank" rel="noopener">
            Termos de Uso
          </a>
          , a{' '}
          <a href="/documentos/privacy_policy" target="_blank" rel="noopener">
            Política de Privacidade
          </a>{' '}
          e o{' '}
          <a href="/documentos/subscription_contract" target="_blank" rel="noopener">
            Contrato de Assinatura
          </a>
          .
        </label>
      </div>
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
