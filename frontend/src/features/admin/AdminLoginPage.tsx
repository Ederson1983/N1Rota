import { useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import { AuthLayout } from '../auth/AuthLayout'
import styles from '../auth/auth.module.css'
import { useAdminSession } from './AdminSessionContext'

export function AdminLoginPage() {
  const { signIn } = useAdminSession()
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await signIn(email, password)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  const message = error?.isValidation ? error.fieldError('email') : error?.message

  return (
    <AuthLayout
      title="Painel Nissitech"
      subtitle="Acesso restrito à equipe Nissitech."
      footer={<>Contas de motoristas entram pela tela de login do N1Rota.</>}
    >
      <form className={styles.form} onSubmit={handleSubmit} noValidate>
        {message && <Alert tone="danger">{message}</Alert>}
        <TextField
          label="E-mail"
          type="email"
          autoComplete="username"
          required
          value={email}
          onChange={(event) => setEmail(event.target.value)}
        />
        <TextField
          label="Senha"
          type="password"
          autoComplete="current-password"
          required
          value={password}
          onChange={(event) => setPassword(event.target.value)}
        />
        <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
          Entrar no painel
        </Button>
      </form>
    </AuthLayout>
  )
}
