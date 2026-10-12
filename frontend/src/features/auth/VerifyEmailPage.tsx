import { useEffect, useRef, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { LoadingState } from '../../components/ui/StatusViews'
import { ApiError } from '../../lib/api/ApiError'
import { useSession } from '../session/SessionContext'
import { verifyEmail } from './authApi'
import { AuthLayout } from './AuthLayout'
import styles from './auth.module.css'

type Outcome = { state: 'verifying' } | { state: 'verified' } | { state: 'failed'; message: string }

const LINK_PARAMS = ['id', 'hash', 'expires', 'signature'] as const
const INCOMPLETE_LINK = 'Link incompleto. Abra o link exatamente como chegou no e-mail.'

/** Destino do link de confirmação: funciona com ou sem sessão neste navegador. */
export function VerifyEmailPage() {
  const [params] = useSearchParams()
  const { status, reload } = useSession()
  const link = Object.fromEntries(LINK_PARAMS.map((name) => [name, params.get(name) ?? '']))
  const complete = LINK_PARAMS.every((name) => link[name] !== '')
  const [outcome, setOutcome] = useState<Outcome>(
    complete ? { state: 'verifying' } : { state: 'failed', message: INCOMPLETE_LINK },
  )
  const started = useRef(false)

  useEffect(() => {
    // Uma única chamada, mesmo com o efeito duplicado do StrictMode.
    if (started.current || !complete) return
    started.current = true

    const [id, hash, expires, signature] = LINK_PARAMS.map((name) => params.get(name) ?? '')
    verifyEmail({ id, hash, expires, signature }).then(
      () => setOutcome({ state: 'verified' }),
      (error: unknown) =>
        setOutcome({
          state: 'failed',
          message: error instanceof ApiError ? error.message : ApiError.network().message,
        }),
    )
  }, [params, complete])

  const signedIn = status === 'authenticated' || status === 'unverified'

  return (
    <AuthLayout
      title="Confirmação de e-mail"
      subtitle="Confirmar o e-mail protege sua conta e libera os módulos financeiros."
      footer={
        <Link className={styles.link} to={signedIn ? '/' : '/entrar'} onClick={() => void reload()}>
          {signedIn ? 'Ir para o N1Rota' : 'Entrar no N1Rota'}
        </Link>
      }
    >
      {outcome.state === 'verifying' && <LoadingState label="Confirmando seu e-mail…" />}
      {outcome.state === 'verified' && (
        <Alert tone="success" title="E-mail confirmado!">
          Sua conta está liberada.
        </Alert>
      )}
      {outcome.state === 'failed' && (
        <Alert tone="danger" title="Não foi possível confirmar">
          {outcome.message} Entre na sua conta para pedir um novo link.
        </Alert>
      )}
    </AuthLayout>
  )
}
