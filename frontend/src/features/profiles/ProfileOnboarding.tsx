import { useState, type FormEvent } from 'react'
import { Brand } from '../../components/brand/Brand'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { ChoiceCards, type Choice } from '../../components/ui/ChoiceCards'
import { ApiError } from '../../lib/api/ApiError'
import type { ProfileType } from '../../lib/api/contracts'
import { useSession } from '../session/SessionContext'
import { PROFILE_DESCRIPTIONS, PROFILE_LABELS } from './labels'
import styles from '../auth/AuthLayout.module.css'
import formStyles from '../auth/auth.module.css'

const CHOICES: Choice<ProfileType>[] = [
  {
    value: 'owner',
    label: PROFILE_LABELS.owner,
    description: PROFILE_DESCRIPTIONS.owner,
    icon: 'vehicle',
  },
  {
    value: 'renter',
    label: PROFILE_LABELS.renter,
    description: PROFILE_DESCRIPTIONS.renter,
    icon: 'rental',
  },
]

/**
 * Conta criada após a contratação ainda não tem perfil de veículo: o
 * primeiro passo dentro do N1Rota é escolher como o motorista trabalha.
 * Veículo, custos e metas são preenchidos depois, nos módulos.
 */
export function ProfileOnboarding() {
  const { user, addProfile } = useSession()
  const [profileType, setProfileType] = useState<ProfileType>('owner')
  const [submitting, setSubmitting] = useState(false)
  const [error, setError] = useState<ApiError | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSubmitting(true)
    setError(null)
    try {
      await addProfile(profileType)
    } catch (caught) {
      setError(caught instanceof ApiError ? caught : ApiError.network())
      setSubmitting(false)
    }
  }

  return (
    <main className={styles.page}>
      <div className={styles.brand}>
        <Brand size="lg" />
      </div>
      <section className={styles.card} aria-labelledby="onboarding-title">
        <h1 id="onboarding-title" className={styles.title}>
          Bem-vindo{user ? `, ${user.name.split(' ')[0]}` : ''}!
        </h1>
        <p className={styles.subtitle}>
          Último passo: conte como você trabalha. Depois você cadastra veículo, custos e metas no
          seu ritmo.
        </p>
        <form className={formStyles.form} onSubmit={handleSubmit} noValidate>
          {error && <Alert tone="danger">{error.message}</Alert>}
          <ChoiceCards<ProfileType>
            legend="Como você trabalha?"
            name="profile_type"
            choices={CHOICES}
            value={profileType}
            onChange={setProfileType}
          />
          <Button type="submit" fullWidth loading={submitting} className={formStyles.submit}>
            Ir para o Dashboard
          </Button>
        </form>
      </section>
    </main>
  )
}
