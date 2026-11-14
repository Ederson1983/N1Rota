import { useEffect, useState, type FormEvent } from 'react'
import { useLocation } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { PasswordField, TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import { AuthLayout } from '../auth/AuthLayout'
import styles from '../auth/auth.module.css'
import { RememberLoginOption, useRememberedLogin } from '../auth/rememberedLogin'
import { fetchSsoPending, fetchSsoStatus, linkSsoIdentity, SSO_START_URL } from './adminApi'
import { useAdminSession } from './AdminSessionContext'
import { NissitechLockup } from './NissitechBrand'

/** Motivos de recusa do retorno da Central (?sso=...), em linguagem de quem está entrando. */
const SSO_MESSAGES: Record<string, string> = {
  state_invalid:
    'A tentativa de entrada pela Nissitech Central expirou ou já foi usada. Abra o administrativo de novo pela Central.',
  denied:
    'A Nissitech Central não autorizou a entrada. Confira se você tem acesso concedido a este produto.',
  exchange_failed:
    'Não foi possível confirmar sua identidade na Nissitech Central. Tente de novo em instantes.',
  account_disabled: 'A conta do painel vinculada a você está desativada.',
  not_configured: 'O acesso pela Nissitech Central não está configurado neste ambiente.',
}

export function AdminLoginPage() {
  const location = useLocation()
  if (location.pathname === '/admin/vincular-central') return <LinkCentralIdentity />
  return <PasswordLogin ssoReason={new URLSearchParams(location.search).get('sso')} />
}

function PasswordLogin({ ssoReason }: { ssoReason: string | null }) {
  const { signIn } = useAdminSession()
  const remembered = useRememberedLogin('admin')
  const [email, setEmail] = useState(remembered.initialEmail)
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)
  const [ssoEnabled, setSsoEnabled] = useState(false)

  useEffect(() => {
    let active = true
    fetchSsoStatus().then(
      (enabled) => {
        if (active) setSsoEnabled(enabled)
      },
      () => undefined,
    )
    return () => {
      active = false
    }
  }, [])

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
  const ssoMessage = ssoReason
    ? (SSO_MESSAGES[ssoReason] ?? 'Não foi possível entrar pela Nissitech Central.')
    : null

  return (
    <AuthLayout
      brand={<NissitechLockup />}
      title="Painel Nissitech"
      subtitle="Acesso restrito à equipe Nissitech."
      footer={<>Contas de motoristas entram pela tela de login do N1Rota.</>}
    >
      {ssoMessage && <Alert tone="warning">{ssoMessage}</Alert>}
      {ssoEnabled && (
        <p>
          <a href={SSO_START_URL}>Entrar com a Nissitech Central</a> (sem segunda senha)
        </p>
      )}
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

/**
 * Primeira entrada de uma pessoa da Central: ela confirma, uma única vez, a própria conta do painel.
 * O vínculo é pela identidade da Central, nunca pelo e-mail; depois disso não há senha a digitar.
 */
function LinkCentralIdentity() {
  const [pending, setPending] = useState<{ name: string | null } | null | undefined>(undefined)
  const [email, setEmail] = useState('')
  const [password, setPassword] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    let active = true
    fetchSsoPending().then(
      (value) => {
        if (active) setPending(value)
      },
      () => {
        if (active) setPending(null)
      },
    )
    return () => {
      active = false
    }
  }, [])

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      window.location.assign(await linkSsoIdentity(email, password))
    } catch (caught) {
      setError(
        caught instanceof ApiError
          ? caught.message
          : 'Não foi possível confirmar agora. Tente de novo.',
      )
      setSubmitting(false)
    }
  }

  return (
    <AuthLayout
      brand={<NissitechLockup />}
      title="Vincular à Nissitech Central"
      subtitle="Confirmação única da sua conta do painel."
      footer={
        <>O vínculo é feito uma vez, pela sua identidade na Central; o e-mail não vincula contas.</>
      }
    >
      {pending === undefined ? null : pending === null ? (
        <Alert tone="warning">
          O pedido de vínculo expirou. Volte à Nissitech Central e abra o administrativo de novo.
        </Alert>
      ) : (
        <form className={styles.form} onSubmit={handleSubmit} noValidate>
          <p>
            {pending.name ? `${pending.name}, esta` : 'Esta'} é a primeira entrada pela Nissitech
            Central. Confirme uma vez a sua conta do painel; nas próximas, a Central basta.
          </p>
          {error && <Alert tone="danger">{error}</Alert>}
          <TextField
            label="E-mail do painel"
            type="email"
            name="email"
            autoComplete="username"
            required
            value={email}
            onChange={(event) => setEmail(event.target.value)}
          />
          <PasswordField
            label="Senha do painel"
            name="password"
            autoComplete="current-password"
            required
            value={password}
            onChange={(event) => setPassword(event.target.value)}
          />
          <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
            Confirmar e entrar
          </Button>
        </form>
      )}
    </AuthLayout>
  )
}
