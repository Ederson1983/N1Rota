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
  changePaymentMethod,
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
  canceled: 'Cancelada (não cobrada)',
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
  cancel_effective: 'Encerrada no fim do período pago',
  withdrawal: 'Desistência (direito de arrependimento)',
  account_deletion: 'Encerrada pela exclusão da conta',
  payment_method_changed: 'Forma de pagamento alterada',
}

/** Horário dos vencimentos (o provedor usa o horário de Brasília). */
const BILLING_TIME_ZONE = 'America/Sao_Paulo'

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
  const activeLicense = data.license?.status === 'active'

  return (
    <div className={styles.stack}>
      {data.gateway.simulated && (
        <Alert tone="warning" title="Ambiente de simulação">
          Nenhum pagamento real é processado aqui. Planos, valores e transações desta tela são de
          teste.
        </Alert>
      )}
      <AccessCard data={data} />
      {data.license && <CourtesyCard license={data.license} />}
      {activeLicense ? null : subscription ? (
        <>
          <ContractCard subscription={subscription} onChange={onChange} />
          {subscription.payment_method === 'pix' &&
            subscription.transactions.some((transaction) => transaction.status === 'pending') && (
              <PixCodeCard />
            )}
          <SubscriptionDetails subscription={subscription} />
        </>
      ) : data.license && !data.gateway.available && data.access.enforced ? (
        <p className={styles.note}>
          A contratação ainda não está disponível. Fale com o suporte para consultar seu acesso.
        </p>
      ) : isFreePhase(data) ? (
        <FreePhaseCard data={data} />
      ) : (
        <PlanChooser data={data} onSubscribed={onChange} />
      )}
    </div>
  )
}

function CourtesyCard({ license }: { license: NonNullable<BillingOverview['license']> }) {
  const { tenant } = useAuthenticatedSession()
  const active = license.status === 'active'
  const scheduledEnd = license.revocation?.effective_at
  const end =
    license.ended_at ??
    (scheduledEnd && (!license.ends_at || scheduledEnd < license.ends_at)
      ? scheduledEnd
      : license.ends_at)
  return (
    <Card
      title={
        active
          ? 'Licença gratuita ativa'
          : license.status === 'pending'
            ? 'Licença gratuita programada'
            : 'Licença gratuita encerrada'
      }
      titleId="billing-license-title"
    >
      <dl className={styles.facts}>
        <Fact label="Modalidade">Licença gratuita, sem cobrança</Fact>
        <Fact label="Início">{formatDate(license.starts_at, tenant.timezone)}</Fact>
        <Fact label="Prazo">{license.ends_at ? 'Prazo determinado' : 'Prazo indeterminado'}</Fact>
        <Fact label={active ? 'Validade' : 'Término'}>
          {end ? formatDate(end, tenant.timezone) : 'Prazo indeterminado'}
        </Fact>
      </dl>
      {active && license.revocation && (
        <Alert tone="info">
          Encerramento da cortesia previsto para {end && formatDate(end, tenant.timezone)}. Seu
          acesso completo permanece até essa data. Não haverá cobrança ou assinatura automática.
        </Alert>
      )}
      <p className={styles.note}>
        {active
          ? 'Seu acesso completo foi concedido gratuitamente pela Nissitech. Esta licença não gera cobranças nem se transforma automaticamente em assinatura paga.'
          : license.status === 'pending'
            ? 'O acesso gratuito será liberado no início informado, sem cobrança automática.'
            : 'Seus dados foram preservados. A licença não gerou cobrança nem assinatura automática.'}
      </p>
    </Card>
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
      {access.enforced && access.reason === 'grace_period' && access.grace_until && (
        <Alert tone="warning" title="Pagamento em aberto">
          Você mantém o acesso completo até o fim de {lastGraceDay(access.grace_until)} (horário de
          Brasília). Depois disso, até o pagamento ser confirmado, o N1Rota fica só para consulta e
          exportação. A reativação é automática quando o pagamento for confirmado.
        </Alert>
      )}
      {access.enforced && access.reason === 'payment_overdue' && (
        <Alert tone="danger" title="Pagamento em atraso há mais de 7 dias">
          Seus dados continuam disponíveis para consulta e exportação. Novos lançamentos e
          alterações voltam automaticamente assim que o pagamento for confirmado.
        </Alert>
      )}
      {access.enforced && access.level === 'read_only' && access.reason !== 'payment_overdue' && (
        <Alert tone="info">
          Sem assinatura ativa você continua consultando e exportando os seus dados, corrigindo o
          cadastro e pedindo a exclusão da conta. Novos lançamentos ficam disponíveis com a
          assinatura ativa.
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
  const [switching, setSwitching] = useState(false)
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
      setSwitching(false)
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
        {subscription.payment_method && (
          <Fact label="Forma de pagamento">
            {PAYMENT_METHOD_SHORT[subscription.payment_method]}
          </Fact>
        )}
        <Fact label="Renovação">
          {scheduled
            ? `Não será renovada. Acesso até ${date(cancellation.effective_at)}`
            : subscription.status === 'active' || subscription.status === 'past_due'
              ? subscription.payment_method === 'pix'
                ? 'Mensal: uma cobrança Pix por mês, paga por você'
                : subscription.payment_method === 'credit_card'
                  ? 'Automática no cartão a cada mês'
                  : 'Automática ao fim de cada período'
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
        {actions.can_update_payment_method && subscription.payment_method && (
          <Button variant="subtle" disabled={busy} onClick={() => setSwitching(true)}>
            {subscription.payment_method === 'pix' ? 'Pagar com cartão' : 'Pagar com Pix'}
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
          Atraso: acesso completo por 7 dias após o vencimento; depois, só consulta e exportação até
          o pagamento ser confirmado (reativação automática).
        </li>
        <li>
          Reembolsos: desistência em até 7 dias após o 1º pagamento (direito de arrependimento);
          demais casos, fale com o suporte pelo e-mail {SUPPORT_EMAIL} ou pelo{' '}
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
      {subscription.payment_method && (
        <ConfirmDialog
          open={switching}
          title={
            subscription.payment_method === 'pix'
              ? 'Passar a pagar com cartão?'
              : 'Passar a pagar com Pix?'
          }
          description={
            subscription.payment_method === 'pix'
              ? 'Vale a partir da próxima cobrança, sem cobrança extra. Você informa o cartão na página de pagamento do Asaas ao pagar a próxima mensalidade; as seguintes passam a ser automáticas.'
              : 'Vale a partir da próxima cobrança, sem cobrança extra. A cada mês você paga a cobrança Pix (QR Code ou copia e cola) nesta tela; o cartão deixa de ser cobrado.'
          }
          confirmLabel="Trocar forma de pagamento"
          busy={busy}
          onConfirm={() =>
            void run(async () => {
              const updated = await changePaymentMethod(
                subscription.payment_method === 'pix' ? 'credit_card' : 'pix',
              )
              if (updated.checkout_url) window.location.assign(updated.checkout_url)
            }, 'Forma de pagamento alterada a partir da próxima cobrança.')
          }
          onCancel={() => setSwitching(false)}
        />
      )}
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

const PAYMENT_METHOD_SHORT: Record<BillingPaymentMethod, string> = {
  credit_card: 'Cartão de crédito',
  pix: 'Pix mensal',
}

/** Último dia com acesso completo (o fim da tolerância é 00h do dia seguinte). */
function lastGraceDay(graceUntil: string): string {
  return formatDate(
    new Date(new Date(graceUntil).getTime() - 1000).toISOString(),
    BILLING_TIME_ZONE,
  )
}

/** Dia do mês dos vencimentos: o da contratação (hoje, em Brasília). */
function billingDay(): number {
  return Number(
    new Intl.DateTimeFormat('pt-BR', { day: 'numeric', timeZone: BILLING_TIME_ZONE }).format(
      new Date(),
    ),
  )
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
            {/* Provedor real: o botão vem depois das condições e do aceite. */}
            {methods.length === 0 && (
              <Button
                disabled={!data.gateway.available || !accepted || !documentOk}
                loading={submitting === plan.code}
                onClick={() => void choose(plan)}
              >
                {data.gateway.simulated ? 'Assinar (simulação)' : 'Assinar'}
              </Button>
            )}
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
      {methods.length > 0 && data.plans[0] && (
        <ContractSummary plan={data.plans[0]} method={method} />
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
          Confirmo a contratação nas condições acima. Li e aceito os{' '}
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
      {methods.length > 0 && data.plans[0] && (
        <Button
          fullWidth
          className={styles.subscribe}
          disabled={!data.gateway.available || !accepted || !documentOk || method === null}
          loading={submitting === data.plans[0].code}
          onClick={() => void choose(data.plans[0])}
        >
          {data.gateway.simulated
            ? 'Contratar (sandbox, sem cobrança real)'
            : `Contratar por ${formatCurrency(data.plans[0].price_amount)} ${INTERVAL_LABELS[data.plans[0].billing_interval]}`}
        </Button>
      )}
      {!data.gateway.available && (
        <p className={styles.note}>A contratação ainda não está disponível.</p>
      )}
    </Card>
  )
}

/** Condições da contratação, exibidas antes da confirmação expressa. */
function ContractSummary({
  plan,
  method,
}: {
  plan: BillingPlan
  method: BillingPaymentMethod | null
}) {
  const day = billingDay()

  return (
    <section className={styles.summary} aria-labelledby="billing-summary-title">
      <h3 id="billing-summary-title" className={styles.summaryTitle}>
        Condições da contratação
      </h3>
      <ul className={styles.list}>
        <li>
          <strong>Preço:</strong> {formatCurrency(plan.price_amount)}{' '}
          {INTERVAL_LABELS[plan.billing_interval]}, com acesso completo a todos os módulos (carro
          próprio e alugado).
        </li>
        <li>
          <strong>Renovação:</strong>{' '}
          {method === 'pix'
            ? 'mensal por Pix: a cada mês é gerada uma cobrança, que você paga pelo QR Code ou copia e cola (não há débito automático).'
            : 'automática no cartão de crédito a cada mês, até você cancelar.'}
        </li>
        <li>
          <strong>Vencimento:</strong> a 1ª mensalidade vence hoje; as seguintes, todo dia {day} (ou
          no último dia do mês, quando ele não tiver o dia {day}).
        </li>
        <li>
          <strong>Atraso:</strong> acesso completo por 7 dias após o vencimento, contados a partir
          do dia seguinte (horário de Brasília). Depois, só consulta e exportação até o pagamento
          ser confirmado; a reativação é automática.
        </li>
        <li>
          <strong>Cancelamento:</strong> a qualquer momento, na tela Assinatura. Não há novas
          cobranças, e você mantém o acesso até o fim do período já pago.
        </li>
        <li>
          <strong>Desistência:</strong> em até 7 dias após o 1º pagamento, com estorno (direito de
          arrependimento).
        </li>
        <li>
          <strong>Forma de pagamento:</strong> pode ser trocada depois, valendo a partir da próxima
          cobrança. Os dados do cartão são digitados na página do Asaas; o N1Rota não os recebe.
        </li>
      </ul>
    </section>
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
