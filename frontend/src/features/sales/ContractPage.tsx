import { useEffect, useState, type FormEvent } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { attributionFromUrl, campaignQuery } from '../../lib/tracking/attribution'
import { consentForServer } from '../../lib/tracking/consent'
import { track } from '../../lib/tracking/tracker'
import { useSession } from '../session/SessionContext'
import { FunnelLayout } from './FunnelLayout'
import { PlanSummary } from './PlanSummary'
import { fetchOffer, identify, openCheckout, type Offer } from './salesApi'
import styles from './Funnel.module.css'

/**
 * Etapa 1 da contratação: só nome e e-mail. Veículo, metas e finanças são
 * preenchidos depois, dentro do N1Rota. Quem já está conectado só confirma.
 */
export function ContractPage() {
  const location = useLocation()
  const navigate = useNavigate()
  const session = useSession()
  const params = new URLSearchParams(location.search)
  const planCode = params.get('plano')

  const [offer, setOffer] = useState<Offer | null>(null)
  const [offerError, setOfferError] = useState<ApiError | null>(null)
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  useEffect(() => {
    let active = true
    fetchOffer(planCode)
      .then((loaded) => {
        if (!active) return
        setOffer(loaded)
        if (loaded.plan)
          void track('ViewContent', {
            value: loaded.plan.price_amount,
            currency: loaded.plan.currency,
          })
      })
      .catch(
        (caught: unknown) =>
          active && setOfferError(caught instanceof ApiError ? caught : ApiError.network()),
      )
    return () => {
      active = false
    }
  }, [planCode])

  const signedIn = session.status === 'authenticated' || session.status === 'unverified'

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)

    try {
      const intent = await identify({
        plan_code: offer?.plan?.code,
        name: signedIn ? undefined : name,
        email: signedIn ? undefined : email,
        attribution: attributionFromUrl(location.search),
        consent: consentForServer(),
      })
      if (intent.lead_event_id) void track('Lead', { eventId: intent.lead_event_id })

      try {
        const checkout = await openCheckout(intent.id)
        await track('InitiateCheckout', {
          eventId: checkout.initiate_event_id,
          value: intent.plan.price_amount,
          currency: intent.plan.currency,
        })
        window.location.assign(checkout.checkout_url)
      } catch {
        // A intenção existe: a página dela mostra a situação e permite tentar de novo.
        navigate(`/contratar/${intent.id}`)
      }
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  if (offer === null && offerError === null) {
    return (
      <FunnelLayout step={1}>
        <LoadingState label="Carregando o plano…" />
      </FunnelLayout>
    )
  }

  if (offer === null || offer.plan === null || !offer.checkout_available) {
    return (
      <FunnelLayout step={1}>
        <div className={styles.card}>
          <h1 className={styles.title}>Contratação indisponível no momento</h1>
          <Alert tone="info">
            {offerError?.message ??
              'Os planos do N1Rota ainda não estão abertos para contratação. Fale com a Nissitech para saber quando abrirão.'}
          </Alert>
        </div>
      </FunnelLayout>
    )
  }

  const accountExists = error?.code === 'account_exists'

  return (
    <FunnelLayout step={1} simulated={offer.simulated}>
      <section className={styles.card} aria-labelledby="contract-title">
        <h1 id="contract-title" className={styles.title}>
          Comece a usar o N1Rota
        </h1>
        <p className={styles.lead}>
          Informe só seu nome e e-mail. Depois do pagamento, você cria sua senha e configura seu
          veículo dentro do sistema.
        </p>

        <PlanSummary plan={offer.plan} />

        <form className={styles.form} onSubmit={handleSubmit} noValidate>
          {error && !accountExists && (
            <Alert tone="danger">
              {error.isValidation ? 'Confira os campos destacados.' : error.message}
            </Alert>
          )}
          {accountExists && (
            <Alert
              tone="info"
              title="Você já tem conta"
              action={
                <Button
                  variant="ghost"
                  onClick={() =>
                    navigate('/entrar', {
                      state: {
                        from: `/contratar${campaignQuery(location.search)}`,
                        notice: 'Entre para continuar a contratação.',
                      },
                    })
                  }
                >
                  Entrar para continuar
                </Button>
              }
            >
              {error.message}
            </Alert>
          )}

          {signedIn ? (
            <Alert tone="info">
              Você está conectado como <strong>{session.user?.name}</strong>. A assinatura será
              ativada nesta conta.
            </Alert>
          ) : (
            <>
              <TextField
                label="Seu nome"
                autoComplete="name"
                required
                value={name}
                onChange={(event) => setName(event.target.value)}
                error={error?.fieldError('name')}
              />
              <TextField
                label="E-mail"
                type="email"
                inputMode="email"
                autoComplete="email"
                autoCapitalize="none"
                required
                value={email}
                onChange={(event) => setEmail(event.target.value)}
                error={error?.fieldError('email')}
                hint="É para ele que enviaremos o link de ativação da conta."
              />
            </>
          )}

          <Button type="submit" fullWidth loading={submitting} className={styles.cta} icon="check">
            Continuar para o pagamento
          </Button>
          <p className={styles.small}>
            Ao continuar, você concorda com os{' '}
            <a href="https://nissitec.com.br/termos-de-uso/" target="_blank" rel="noopener">
              Termos de Uso
            </a>{' '}
            e a{' '}
            <a
              href="https://nissitec.com.br/politica-de-privacidade/"
              target="_blank"
              rel="noopener"
            >
              Política de Privacidade
            </a>
            . Nenhum valor é cobrado nesta etapa.
          </p>
        </form>
      </section>
    </FunnelLayout>
  )
}
