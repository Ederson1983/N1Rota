import { useState, type FormEvent } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import { useSession } from '../session/SessionContext'
import { resetPassword } from './authApi'
import { AuthLayout } from './AuthLayout'
import styles from './auth.module.css'

/** Destino do link de redefinição (?token=…&email=…). */
export function ResetPasswordPage() {
  const [params] = useSearchParams()
  const navigate = useNavigate()
  const { reload } = useSession()
  const token = params.get('token') ?? ''
  const email = params.get('email') ?? ''
  const [password, setPassword] = useState('')
  const [confirmation, setConfirmation] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)

    try {
      const message = await resetPassword({
        token,
        email,
        password,
        password_confirmation: confirmation,
      })
      // O servidor encerrou todas as sessões, inclusive a deste navegador.
      await reload()
      void navigate('/entrar', { replace: true, state: { notice: message } })
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  const linkError = error?.fieldError('token') ?? error?.fieldError('email')

  return (
    <AuthLayout
      title="Criar nova senha"
      subtitle="Depois de salvar, todas as sessões abertas da sua conta serão encerradas."
      footer={
        <Link className={styles.link} to="/esqueci-senha">
          Pedir um novo link
        </Link>
      }
    >
      {token === '' || email === '' ? (
        <Alert tone="danger" title="Link incompleto">
          Abra o link exatamente como chegou no e-mail ou peça um novo.
        </Alert>
      ) : (
        <form className={styles.form} onSubmit={handleSubmit} noValidate>
          {linkError && <Alert tone="danger">{linkError}</Alert>}
          {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
          <TextField label="E-mail" type="email" value={email} readOnly autoComplete="username" />
          <TextField
            label="Nova senha"
            type="password"
            autoComplete="new-password"
            required
            hint="Mínimo de 8 caracteres, com letras e números."
            value={password}
            error={error?.fieldError('password')}
            onChange={(event) => setPassword(event.target.value)}
          />
          <TextField
            label="Confirme a nova senha"
            type="password"
            autoComplete="new-password"
            required
            value={confirmation}
            onChange={(event) => setConfirmation(event.target.value)}
          />
          <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
            Salvar nova senha
          </Button>
        </form>
      )}
    </AuthLayout>
  )
}
