import { useState, type FormEvent } from 'react'
import { Link, useLocation } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { PasswordField, TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import { campaignQuery } from '../../lib/tracking/attribution'
import { useSession } from '../session/SessionContext'
import { AuthLayout } from './AuthLayout'
import { RememberLoginOption, useRememberedLogin } from './rememberedLogin'
import styles from './auth.module.css'

export function LoginPage() {
  const { signIn, notice: sessionNotice } = useSession()
  const location = useLocation()
  const notice = (location.state as { notice?: string } | null)?.notice ?? sessionNotice
  const remembered = useRememberedLogin('driver')
  const [email, setEmail] = useState(remembered.initialEmail)
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)

    try {
      await signIn({ email, password })
      remembered.onSignedIn(email)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  // Erro de credenciais é exibido no topo: não indica qual campo está errado.
  const formMessage = error?.isValidation ? error.fieldError('email') : error?.message

  return (
    <AuthLayout
      title="Entrar no N1Rota"
      compact
      footer={
        <>
          Ainda não tem conta?{' '}
          {/* A origem da campanha acompanha quem passa do login para o cadastro. */}
          <Link
            className={`${styles.link} ${styles.touchLink}`}
            to={`/cadastro${campaignQuery(location.search)}`}
          >
            Criar conta
          </Link>
        </>
      }
    >
      <form className={`${styles.form} ${styles.loginForm}`} onSubmit={handleSubmit} noValidate>
        {notice && !formMessage && <Alert tone="info">{notice}</Alert>}
        {formMessage && <Alert tone="danger">{formMessage}</Alert>}
        <TextField
          label="E-mail"
          type="email"
          autoCapitalize="none"
          autoCorrect="off"
          spellCheck={false}
          name="email"
          autoComplete="username"
          inputMode="email"
          required
          value={email}
          onChange={(event) => setEmail(event.target.value)}
        />
        <PasswordField
          label="Senha"
          name="password"
          autoComplete="current-password"
          required
          value={password}
          onChange={(event) => setPassword(event.target.value)}
        />
        <RememberLoginOption
          compact
          checked={remembered.remember}
          onChange={remembered.setRemember}
        />
        <Link className={`${styles.link} ${styles.forgot} ${styles.touchLink}`} to="/esqueci-senha">
          Esqueci minha senha
        </Link>
        <p className={styles.hint}>A sessão encerra após 30 minutos de inatividade.</p>
        <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
          Entrar
        </Button>
      </form>
    </AuthLayout>
  )
}
