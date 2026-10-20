import { useState, type FormEvent } from 'react'
import { Link, useLocation } from 'react-router'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { ChoiceCards, type Choice } from '../../components/ui/ChoiceCards'
import { PasswordField, TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import type { ProfileType } from '../../lib/api/contracts'
import { attributionFromUrl, campaignQuery } from '../../lib/tracking/attribution'
import { consentForServer } from '../../lib/tracking/consent'
import { PROFILE_DESCRIPTIONS, PROFILE_LABELS } from '../profiles/labels'
import { useSession } from '../session/SessionContext'
import { AuthLayout } from './AuthLayout'
import styles from './auth.module.css'

const PROFILE_CHOICES: Choice<ProfileType>[] = [
  {
    value: 'owner',
    label: PROFILE_LABELS.owner,
    description: PROFILE_DESCRIPTIONS.owner,
    icon: 'key',
  },
  {
    value: 'renter',
    label: PROFILE_LABELS.renter,
    description: PROFILE_DESCRIPTIONS.renter,
    icon: 'handshake',
  },
]

export function RegisterPage() {
  const { signUp } = useSession()
  const location = useLocation()
  const [profileType, setProfileType] = useState<ProfileType>('owner')
  const [name, setName] = useState('')
  const [email, setEmail] = useState('')
  const [phone, setPhone] = useState('')
  const [password, setPassword] = useState('')
  const [passwordConfirmation, setPasswordConfirmation] = useState('')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)

    try {
      const registration = await signUp({
        name,
        email,
        password,
        password_confirmation: passwordConfirmation,
        profile_type: profileType,
        ...(phone.trim() ? { phone: phone.trim() } : {}),
        attribution: attributionFromUrl(location.search),
        consent: consentForServer(),
      })
      // Documento novo remove tags de publicidade já carregadas antes do link secreto.
      window.location.assign(
        registration.checkout_id
          ? `/contratar/${registration.checkout_id}`
          : '/contratar?recuperar=1',
      )
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  return (
    <AuthLayout
      title="Bem-vindo ao N1Rota"
      subtitle="Configure seu perfil para descobrir quanto você realmente ganha."
      footer={
        <>
          Já tem conta?{' '}
          <Link className={styles.link} to={`/entrar${campaignQuery(location.search)}`}>
            Entrar
          </Link>
        </>
      }
    >
      <form className={styles.form} onSubmit={handleSubmit} noValidate>
        {error && !error.isValidation && <Alert tone="danger">{error.message}</Alert>}
        <ChoiceCards<ProfileType>
          legend="Como você trabalha?"
          name="profile_type"
          choices={PROFILE_CHOICES}
          value={profileType}
          onChange={setProfileType}
          error={error?.fieldError('profile_type')}
        />
        <TextField
          label="Seu nome"
          name="name"
          autoComplete="name"
          placeholder="Ex.: Carlos Silva"
          required
          value={name}
          onChange={(event) => setName(event.target.value)}
          error={error?.fieldError('name')}
        />
        <TextField
          label="E-mail"
          name="email"
          type="email"
          autoCapitalize="none"
          autoCorrect="off"
          spellCheck={false}
          autoComplete="email"
          inputMode="email"
          required
          value={email}
          onChange={(event) => setEmail(event.target.value)}
          error={error?.fieldError('email')}
        />
        <TextField
          label="Telefone/WhatsApp (opcional)"
          name="phone"
          type="tel"
          autoComplete="tel-national"
          inputMode="tel"
          placeholder="(11) 91234-5678"
          hint="Fixo ou celular com DDD. Usado só para contato sobre a sua conta."
          value={phone}
          onChange={(event) => setPhone(event.target.value)}
          error={error?.fieldError('phone')}
        />
        <PasswordField
          label="Senha"
          name="password"
          autoComplete="new-password"
          hint="Mínimo de 8 caracteres, com letras e números."
          required
          value={password}
          onChange={(event) => setPassword(event.target.value)}
          error={error?.fieldError('password')}
        />
        <PasswordField
          label="Confirme a senha"
          name="password_confirmation"
          autoComplete="new-password"
          required
          value={passwordConfirmation}
          onChange={(event) => setPasswordConfirmation(event.target.value)}
        />
        <p className={`${styles.hint} ${styles.legalLinks}`}>
          Documentos da contratação:{' '}
          <a
            className={styles.link}
            href="/documentos/terms_of_use"
            target="_blank"
            rel="noopener noreferrer"
          >
            Termos de Uso
          </a>
          {' · '}
          <a
            className={styles.link}
            href="/documentos/subscription_contract"
            target="_blank"
            rel="noopener noreferrer"
          >
            Contrato de Assinatura
          </a>
          {' · '}
          <a
            className={styles.link}
            href="/documentos/privacy_policy"
            target="_blank"
            rel="noopener noreferrer"
          >
            Política de Privacidade
          </a>
          .
        </p>
        <Button type="submit" fullWidth loading={submitting} className={styles.submit}>
          Começar
        </Button>
      </form>
    </AuthLayout>
  )
}
