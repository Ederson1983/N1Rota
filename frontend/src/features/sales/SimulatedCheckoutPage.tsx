import { useEffect, useState } from 'react'
import { useNavigate, useParams } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { FunnelLayout } from './FunnelLayout'
import { PlanSummary } from './PlanSummary'
import {
  completeSimulatedCheckout,
  fetchSimulatedCheckout,
  type SimulatedCheckout,
  type SimulatedOutcome,
} from './salesApi'
import styles from './Funnel.module.css'

const OUTCOMES: Array<{
  value: SimulatedOutcome
  label: string
  variant: 'primary' | 'ghost' | 'danger'
}> = [
  { value: 'approve', label: 'Aprovar pagamento', variant: 'primary' },
  { value: 'pending', label: 'Deixar pendente (ex.: boleto/Pix em análise)', variant: 'ghost' },
  { value: 'decline', label: 'Recusar pagamento', variant: 'danger' },
  { value: 'cancel', label: 'Desistir e voltar', variant: 'ghost' },
]

/**
 * PROVEDOR DE PAGAMENTO SIMULADO (somente desenvolvimento e testes). Faz o
 * papel da página hospedada de um gateway real: o resultado escolhido vira
 * um webhook assinado processado pelo backend, como em produção.
 */
export function SimulatedCheckoutPage() {
  const { reference = '' } = useParams()
  const navigate = useNavigate()
  const [checkout, setCheckout] = useState<SimulatedCheckout | null>(null)
  const [error, setError] = useState<ApiError | null>(null)
  const [busy, setBusy] = useState<SimulatedOutcome | null>(null)

  useEffect(() => {
    fetchSimulatedCheckout(reference)
      .then(setCheckout)
      .catch((caught: unknown) =>
        setError(caught instanceof ApiError ? caught : ApiError.network()),
      )
  }, [reference])

  async function choose(outcome: SimulatedOutcome) {
    setBusy(outcome)
    setError(null)
    try {
      const returnPath = await completeSimulatedCheckout(reference, outcome)
      navigate(returnPath)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setBusy(null)
    }
  }

  return (
    <FunnelLayout step={2} simulated>
      <section className={styles.card} aria-labelledby="simulated-title">
        <p className={styles.simulatedBanner} role="note">
          PROVEDOR DE PAGAMENTO SIMULADO — nenhum dinheiro é movimentado
        </p>
        <h1 id="simulated-title" className={styles.title}>
          Pagamento
        </h1>

        {error && checkout === null ? (
          <ErrorState error={error} onRetry={() => window.location.reload()} />
        ) : checkout === null ? (
          <LoadingState label="Abrindo o pagamento…" />
        ) : (
          <>
            <PlanSummary plan={{ ...checkout.plan, code: '', description: null }} />
            {checkout.status !== 'open' && (
              <Alert tone="info">
                Este checkout já foi encerrado ({checkout.status}). Volte para a contratação para
                ver a situação.
              </Alert>
            )}
            {error && <Alert tone="danger">{error.message}</Alert>}
            <p className={styles.small}>
              Escolha o resultado que o provedor deve informar. Em produção, esta tela é a página do
              gateway de pagamento contratado.
            </p>
            <div className={styles.outcomes}>
              {OUTCOMES.map((outcome) => (
                <Button
                  key={outcome.value}
                  variant={outcome.variant}
                  fullWidth
                  className={outcome.value === 'approve' ? styles.cta : undefined}
                  loading={busy === outcome.value}
                  disabled={busy !== null || checkout.status !== 'open'}
                  onClick={() => void choose(outcome.value)}
                >
                  {outcome.label}
                </Button>
              ))}
            </div>
          </>
        )}
      </section>
    </FunnelLayout>
  )
}
