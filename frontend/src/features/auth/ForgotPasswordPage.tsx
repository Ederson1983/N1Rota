import { useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import { requestPasswordReset } from './authApi'
import { AuthLayout } from './AuthLayout'
import styles from './auth.module.css'

/** A resposta é a mesma exista ou não a conta: nada é revelado sobre o e-mail. */
export function ForgotPasswordPage() {
  const [email, setEmail] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [sentMessage, setSentMessage] = useState<string | null>(null)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)

    try {
      setSentMessage(await requestPasswordReset(email))
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <AuthLayout
      title="Recuperar senha"
      subtitle="Informe o e-mail da sua conta. Enviaremos um link para criar uma nova senha."
      footer={
        <Link className={styles.link} to="/entrar">
          Voltar para o login
        </Link>
      }
    >
      {sentMessage ? (
        <Alert tone="success" title="Verifique seu e-mail">
          {sentMessage} O link vale por 60 minutos.
        </Alert>
      ) : (
        <form className={styles.form} onSubmit={handleSubmit} noValidate>
          {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
          <TextField
            label="E-mail"
            type="email"
            autoComplete="email"
            inputMode="email"
            required
            value={email}
            error={error?.fieldError('email')}
            onChange={(event) => setEmail(event.target.value)}
          />
          <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
            Enviar link
          </Button>
        </form>
      )}
    </AuthLayout>
  )
}
