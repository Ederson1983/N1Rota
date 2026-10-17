import { useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { PasswordField, TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import { AuthLayout } from '../auth/AuthLayout'
import styles from '../auth/auth.module.css'
import { RememberLoginOption, useRememberedLogin } from '../auth/rememberedLogin'
import { useAdminSession } from './AdminSessionContext'
import { NissitechLockup } from './NissitechBrand'

export function AdminLoginPage() {
  const { signIn } = useAdminSession()
  const remembered = useRememberedLogin('admin')
  const [email, setEmail] = useState(remembered.initialEmail)
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await signIn(email, password)
      remembered.onSignedIn(email)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  const message = error?.isValidation ? error.fieldError('email') : error?.message

  return (
    <AuthLayout
      brand={<NissitechLockup />}
      title="Painel Nissitech"
      subtitle="Acesso restrito à equipe Nissitech."
      footer={<>Contas de motoristas entram pela tela de login do N1Rota.</>}
    >
      <form className={styles.form} onSubmit={handleSubmit} noValidate>
        {message && <Alert tone="danger">{message}</Alert>}
        <TextField
          label="E-mail"
          type="email"
          name="email"
          autoComplete="username"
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
        <RememberLoginOption checked={remembered.remember} onChange={remembered.setRemember} />
        <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
          Entrar no painel
        </Button>
      </form>
    </AuthLayout>
  )
}
