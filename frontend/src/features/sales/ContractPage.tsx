import { useEffect, useState, type FormEvent } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { attributionFromUrl, campaignQuery } from '../../lib/tracking/attribution'
import { consentForServer } from '../../lib/tracking/consent'
import { SUPPORT_WHATSAPP_URL, supportMailto } from '../../lib/support'
import { track } from '../../lib/tracking/tracker'
import { useSession } from '../session/SessionContext'
import { FunnelLayout } from './FunnelLayout'
import { PlanSummary } from './PlanSummary'
import { RecoverCheckoutForm } from './RecoverCheckoutForm'
import { CommercialCheckoutReview } from './CommercialCheckoutReview'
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
  const [acceptTerms, setAcceptTerms] = useState(false)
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
        accept_terms: acceptTerms,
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

  if (
    offer === null ||
    offer.plan === null ||
    !offer.checkout_available ||
    offer.legal_ready === false
  ) {
    return (
      <FunnelLayout step={1}>
        <div className={styles.card}>
          <h1 className={styles.title}>Contratação indisponível no momento</h1>
          <Alert tone="info">
            {offerError?.message ??
              'A contratação online está temporariamente indisponível. Fale com a equipe Nissitech para assinar o N1Rota.'}
          </Alert>
          <div className={styles.interest}>
            <a
              className={styles.interestLink}
              href={`${SUPPORT_WHATSAPP_URL}?text=${encodeURIComponent('Olá! Quero assinar o N1Rota.')}`}
              target="_blank"
              rel="noopener noreferrer"
            >
              Falar pelo WhatsApp
            </a>
            <a className={styles.interestLink} href={supportMailto('Quero assinar o N1Rota')}>
              Enviar e-mail
            </a>
          </div>
        </div>
      </FunnelLayout>
    )
  }

  const accountExists = error?.code === 'account_exists'

  if (offer.provider === 'asaas' || !offer.simulated) {
    return (
      <FunnelLayout step={1}>
        <section className={styles.card}>
          <h1 className={styles.title}>Contratar o N1Rota</h1>
          <PlanSummary plan={offer.plan} />
          {error && <Alert tone="danger">{error.message}</Alert>}
          {signedIn ? (
            <CommercialCheckoutReview
              busy={submitting}
              onPay={async (payment) => {
                setSubmitting(true)
                try {
                  const intent = await identify({
                    plan_code: offer.plan?.code,
                    attribution: attributionFromUrl(location.search),
                    consent: consentForServer(),
                    accept_terms: true,
                  })
                  const checkout = await openCheckout(intent.id, payment)
                  window.location.assign(checkout.checkout_url)
                } catch (caught) {
                  setError(caught instanceof ApiError ? caught : ApiError.network())
                  setSubmitting(false)
                }
              }}
            />
          ) : (
            <>
              <p>
                Cadastre-se para escolher o pagamento. O cadastro não abre sessão nem libera acesso
                ao N1Rota.
              </p>
              <Button onClick={() => navigate(`/cadastro${campaignQuery(location.search)}`)}>
                Cadastrar para contratar
              </Button>
            </>
          )}
          <RecoverCheckoutForm />
        </section>
      </FunnelLayout>
    )
  }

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

          <div className={styles.terms}>
            <input
              id="accept-terms"
              type="checkbox"
              checked={acceptTerms}
              onChange={(event) => setAcceptTerms(event.target.checked)}
              aria-invalid={error?.fieldError('accept_terms') ? true : undefined}
              aria-describedby="accept-terms-links"
            />
            <label htmlFor="accept-terms">
              Li e aceito os Termos de Uso e a Política de Privacidade
              {offer.legal_documents?.some(
                (document) => document.type === 'subscription_contract',
              ) && ', incluindo o Contrato de Assinatura'}
              .
            </label>
          </div>
          <p id="accept-terms-links" className={styles.small}>
            Leia antes:{' '}
            <LegalLink
              type="terms_of_use"
              label="Termos de Uso"
              documents={offer.legal_documents}
            />
            {' · '}
            <LegalLink
              type="privacy_policy"
              label="Política de Privacidade"
              documents={offer.legal_documents}
            />
            {offer.legal_documents?.some(
              (document) => document.type === 'subscription_contract',
            ) && (
              <>
                {' · '}
                <LegalLink
                  type="subscription_contract"
                  label="Contrato de Assinatura"
                  documents={offer.legal_documents}
                />
              </>
            )}
            . Este aceite é separado das preferências de cookies e de comunicação.
          </p>
          {error?.fieldError('accept_terms') && (
            <Alert tone="danger">{error.fieldError('accept_terms')}</Alert>
          )}

          <Button type="submit" fullWidth loading={submitting} className={styles.cta} icon="check">
            Continuar para o pagamento
          </Button>
          <p className={styles.small}>Nenhum valor é cobrado nesta etapa.</p>
        </form>
      </section>
    </FunnelLayout>
  )
}

const SITE_PAGES: Record<string, string> = {
  terms_of_use: 'https://nissitec.com.br/termos-de-uso/',
  privacy_policy: 'https://nissitec.com.br/politica-de-privacidade/',
}

/** Versão publicada no N1Rota quando existir; senão, a página do site institucional. */
function LegalLink({
  type,
  label,
  documents,
}: {
  type: string
  label: string
  documents: Offer['legal_documents']
}) {
  const published = documents?.find((document) => document.type === type)
  const href = published ? `/documentos/${type}` : SITE_PAGES[type]

  return (
    <a href={href} target="_blank" rel="noopener">
      {label}
      {published ? ` (versão ${published.version})` : ''}
    </a>
  )
}
