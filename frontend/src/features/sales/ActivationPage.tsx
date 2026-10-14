import { useEffect, useState, type FormEvent } from 'react'
import { useLocation, useNavigate } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { useSession } from '../session/SessionContext'
import { FunnelLayout } from './FunnelLayout'
import { activateAccount, inspectActivation, resendActivation } from './salesApi'
import styles from './Funnel.module.css'

/**
 * Primeiro acesso após o pagamento: o link do e-mail leva até aqui, o
 * motorista cria a senha e entra direto. Link vencido permite pedir outro.
 */
export function ActivationPage() {
  const location = useLocation()
  const navigate = useNavigate()
  const { reload } = useSession()
  const params = new URLSearchParams(location.search)
  const token = params.get('token') ?? ''
  const intentId = params.get('pedido')

  const [account, setAccount] = useState<{ name: string; email: string } | null>(null)
  const [linkError, setLinkError] = useState<ApiError | null>(null)
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)
  const [resent, setResent] = useState(false)

  useEffect(() => {
    inspectActivation(token)
      .then(setAccount)
      .catch((caught: unknown) =>
        setLinkError(caught instanceof ApiError ? caught : ApiError.network()),
      )
  }, [token])

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await activateAccount(token, password, confirmation)
      await reload()
      navigate('/', { replace: true })
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  async function requestNewLink() {
    if (!intentId) return
    try {
      await resendActivation(intentId)
      setResent(true)
    } catch (caught) {
      setLinkError(caught instanceof ApiError ? caught : ApiError.network())
    }
  }

  if (account === null && linkError === null) {
    return (
      <FunnelLayout step={3}>
        <LoadingState label="Conferindo o link…" />
      </FunnelLayout>
    )
  }

  return (
    <FunnelLayout step={3}>
      <section className={styles.card} aria-labelledby="activation-title">
        <h1 id="activation-title" className={styles.title}>
          {account ? `Crie sua senha, ${account.name.split(' ')[0]}` : 'Ativar conta'}
        </h1>

        {linkError && (
          <Alert
            tone={linkError.code === 'activation_expired' ? 'warning' : 'danger'}
            action={
              linkError.code === 'activation_expired' && intentId && !resent ? (
                <Button variant="ghost" onClick={() => void requestNewLink()}>
                  Enviar novo link
                </Button>
              ) : (
                <Button variant="ghost" onClick={() => navigate('/entrar')}>
                  Ir para o login
                </Button>
              )
            }
          >
            {resent ? 'Enviamos um novo link para o seu e-mail.' : linkError.message}
          </Alert>
        )}

        {account && (
          <form className={styles.form} onSubmit={handleSubmit} noValidate>
            <p className={styles.lead}>
              Conta: <strong>{account.email}</strong>. Use uma senha que só você saiba.
            </p>
            {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
            <TextField
              label="Nova senha"
              type="password"
              autoComplete="new-password"
              required
              value={password}
              onChange={(event) => setPassword(event.target.value)}
              error={error?.fieldError('password')}
              hint="Mínimo de 8 caracteres."
            />
            <TextField
              label="Confirme a senha"
              type="password"
              autoComplete="new-password"
              required
              value={confirmation}
              onChange={(event) => setConfirmation(event.target.value)}
            />
            <Button type="submit" fullWidth loading={submitting} className={styles.cta}>
              Ativar e entrar
            </Button>
          </form>
        )}
      </section>
    </FunnelLayout>
  )
}
