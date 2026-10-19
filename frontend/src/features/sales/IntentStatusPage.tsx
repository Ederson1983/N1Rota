import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Icon, type IconName } from '../../components/icons/Icon'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { track, trackPurchaseOnce } from '../../lib/tracking/tracker'
import { FunnelLayout } from './FunnelLayout'
import { PlanSummary } from './PlanSummary'
import { CommercialCheckoutReview } from './CommercialCheckoutReview'
import { RecoverCheckoutForm } from './RecoverCheckoutForm'
import type { CheckoutPaymentInput } from './salesApi'
import {
  fetchIntent,
  openCheckout,
  resendActivation,
  type CheckoutIntent,
  type IntentStatus,
} from './salesApi'
import styles from './Funnel.module.css'

const POLL_MS = 4000
// Estados que ainda podem mudar sozinhos (webhook do provedor a caminho).
const WAITING: IntentStatus[] = ['checkout_open', 'payment_pending']

/**
 * Situação da contratação, consultada sempre no servidor: serve de retorno
 * do checkout externo, de página após recarregar e de reentrada vinda de
 * outro navegador. "Pago" só aparece depois da confirmação do provedor.
 */
export function IntentStatusPage() {
  const { id = '' } = useParams()
  const navigate = useNavigate()
  const loader = useCallback((signal: AbortSignal) => fetchIntent(id, signal), [id])
  const resource = useApiResource(loader)
  const intent = resource.data
  const loadError = resource.error
  const { reload } = resource
  const load = reload
  const [busy, setBusy] = useState(false)
  const [actionError, setActionError] = useState<ApiError | null>(null)
  const [resent, setResent] = useState(false)
  const polls = useRef(0)

  // Acompanha a confirmação por alguns minutos; depois, só ao tocar em "Atualizar".
  useEffect(() => {
    if (intent === null || !WAITING.includes(intent.status) || polls.current > 45) return
    const timer = window.setTimeout(() => {
      polls.current += 1
      reload()
    }, POLL_MS)
    return () => window.clearTimeout(timer)
  }, [intent, reload])

  useEffect(() => {
    if (intent?.purchase_event_id && (intent.status === 'paid' || intent.status === 'activated')) {
      trackPurchaseOnce(intent.purchase_event_id, intent.plan.price_amount, intent.plan.currency)
    }
  }, [intent])

  async function retryCheckout(payment?: CheckoutPaymentInput) {
    if (intent === null) return
    setBusy(true)
    setActionError(null)
    try {
      const checkout = await openCheckout(intent.id, payment)
      await track('InitiateCheckout', {
        eventId: checkout.initiate_event_id,
        value: intent.plan.price_amount,
        currency: intent.plan.currency,
      })
      window.location.assign(checkout.checkout_url)
    } catch (caught) {
      setActionError(caught instanceof ApiError ? caught : ApiError.network())
      setBusy(false)
      load()
    }
  }

  async function resend() {
    if (intent === null) return
    setBusy(true)
    try {
      await resendActivation(intent.id)
      setResent(true)
    } catch (caught) {
      setActionError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setBusy(false)
    }
  }

  if (loadError && intent === null) {
    return (
      <FunnelLayout>
        {loadError.status === 404 ? (
          <div className={styles.card}>
            <h1 className={styles.title}>Contratação não encontrada</h1>
            <p className={styles.lead}>Confira o link ou comece de novo.</p>
            <Link className={styles.small} to="/contratar">
              Começar a contratação
            </Link>
          </div>
        ) : (
          <ErrorState error={loadError} onRetry={() => load()} />
        )}
      </FunnelLayout>
    )
  }

  if (intent === null) {
    return (
      <FunnelLayout>
        <LoadingState label="Consultando sua contratação…" />
      </FunnelLayout>
    )
  }

  const view = presentation(intent)
  const step = intent.status === 'paid' || intent.status === 'activated' ? 3 : 2

  return (
    <FunnelLayout step={step} simulated={intent.is_simulated}>
      <section className={styles.card} aria-labelledby="intent-title" aria-live="polite">
        <span className={`${styles.statusIcon} ${styles[view.tone]}`}>
          <Icon name={view.icon} size={28} />
        </span>
        <h1 id="intent-title" className={`${styles.title} ${styles.center}`}>
          {view.title}
        </h1>
        <p className={`${styles.lead} ${styles.center}`}>{view.text(intent)}</p>

        <PlanSummary plan={intent.plan} />
        {(intent.provider === 'asaas' || !intent.is_simulated) &&
          (view.action === 'checkout' || view.action === 'wait') && (
            <CommercialCheckoutReview busy={busy} onPay={retryCheckout} />
          )}
        <p>
          Para cancelamento, arrependimento ou restituição, inclusive antes da ativação, fale com a
          Nissitech: <a href="mailto:nissilab.tech@gmail.com">nissilab.tech@gmail.com</a>. Não é
          necessário login para pedir atendimento.
        </p>

        {actionError && <Alert tone="danger">{actionError.message}</Alert>}
        {resent && (
          <Alert tone="success">
            Se o pagamento estiver confirmado, um novo link foi enviado para o seu e-mail.
          </Alert>
        )}
        {intent.dev_mailbox_url && view.action === 'activation' && (
          <Alert tone="info" title="Ambiente de desenvolvimento">
            Nenhum e-mail sai para a internet: as mensagens ficam na caixa de testes.{' '}
            <a href={intent.dev_mailbox_url} target="_blank" rel="noopener noreferrer">
              Abrir a caixa de testes
            </a>
          </Alert>
        )}

        <div className={styles.actions}>
          {view.action === 'checkout' && intent.is_simulated && intent.provider !== 'asaas' && (
            <Button
              fullWidth
              className={styles.cta}
              loading={busy}
              onClick={() => void retryCheckout()}
            >
              {intent.status === 'checkout_open' && intent.checkout?.reusable
                ? 'Voltar ao pagamento'
                : 'Tentar pagar de novo'}
            </Button>
          )}
          {view.action === 'wait' && (
            <Button variant="ghost" fullWidth onClick={() => load()}>
              Atualizar situação
            </Button>
          )}
          {view.action === 'activation' &&
            (!intent.existing_account || intent.commercial_registration) && (
              <Button variant="ghost" fullWidth loading={busy} onClick={() => void resend()}>
                Reenviar link de ativação
              </Button>
            )}
          {(view.action === 'login' ||
            (view.action === 'activation' &&
              intent.existing_account &&
              !intent.commercial_registration)) && (
            <Button fullWidth className={styles.cta} onClick={() => navigate('/entrar')}>
              Entrar no N1Rota
            </Button>
          )}
          {view.action === 'restart' && (
            <Button fullWidth className={styles.cta} onClick={() => navigate('/contratar')}>
              Começar de novo
            </Button>
          )}
        </div>
        <RecoverCheckoutForm />
      </section>
    </FunnelLayout>
  )
}

interface View {
  tone: 'ok' | 'wait' | 'bad'
  icon: IconName
  title: string
  text(intent: CheckoutIntent): string
  action: 'checkout' | 'wait' | 'activation' | 'login' | 'restart' | 'none'
}

function presentation(intent: CheckoutIntent): View {
  switch (intent.status) {
    case 'paid':
      return intent.existing_account && !intent.commercial_registration
        ? {
            tone: 'ok',
            icon: 'check',
            title: 'Pagamento confirmado!',
            text: () => 'A assinatura já está ativa na sua conta. É só entrar.',
            action: 'login',
          }
        : {
            tone: 'ok',
            icon: 'check',
            title: 'Pagamento confirmado!',
            text: (i) =>
              `Enviamos um link para ${i.email_hint ?? 'o seu e-mail'}. Abra a mensagem para criar sua senha e entrar.`,
            action: 'activation',
          }
    case 'activated':
      return {
        tone: 'ok',
        icon: 'check',
        title: 'Conta ativada',
        text: () => 'Sua conta já está pronta. Entre para continuar.',
        action: 'login',
      }
    case 'payment_pending':
      return {
        tone: 'wait',
        icon: 'dailyTarget',
        title: 'Pagamento em processamento',
        text: () =>
          'Assim que o provedor confirmar, sua conta é liberada e você recebe o e-mail de ativação. Pode fechar esta página.',
        action: 'wait',
      }
    case 'checkout_open':
      return {
        tone: 'wait',
        icon: 'dailyTarget',
        title: 'Aguardando a confirmação do pagamento',
        text: () =>
          'Se você já pagou, a confirmação chega em instantes. Se não concluiu, volte ao pagamento.',
        action: 'checkout',
      }
    case 'payment_declined':
      return {
        tone: 'bad',
        icon: 'alert',
        title: 'Pagamento recusado',
        text: () => 'O acesso continua pendente. Você pode retomar com outro meio de pagamento.',
        action: 'checkout',
      }
    case 'abandoned':
      return {
        tone: 'wait',
        icon: 'alert',
        title: 'Pagamento não finalizado',
        text: () => 'O pagamento não foi concluído. Você pode retomar quando quiser.',
        action: 'checkout',
      }
    case 'identified':
      return {
        tone: 'wait',
        icon: 'card',
        title: 'Falta o pagamento',
        text: () => 'Seus dados foram recebidos. Continue para o pagamento.',
        action: 'checkout',
      }
    case 'expired':
      return {
        tone: 'bad',
        icon: 'alert',
        title: 'Esta tentativa expirou',
        text: () => 'Recupere o link pelo e-mail para retomar a mesma contratação com segurança.',
        action: 'restart',
      }
    case 'requires_review':
      return {
        tone: 'wait',
        icon: 'alert',
        title: 'Pagamento recebido para análise',
        text: () =>
          'Esta contratação precisa de análise da Nissitech. Entre em contato pelo canal abaixo; não faça outro pagamento.',
        action: 'none',
      }
  }
}
