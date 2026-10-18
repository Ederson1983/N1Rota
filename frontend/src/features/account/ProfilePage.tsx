import { useState, type FormEvent } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { CheckboxChips } from '../../components/ui/CheckboxChips'
import { SelectField, TextField } from '../../components/ui/Field'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { AccountInput, Platform, ProfileType } from '../../lib/api/contracts'
import { fieldErrors } from '../../lib/api/fieldErrors'
import { formatPhone } from '../../lib/phone'
import { PLATFORM_LABELS, PLATFORMS } from '../earnings/labels'
import { PROFILE_DESCRIPTIONS, PROFILE_LABELS, PROFILE_TYPES } from '../profiles/labels'
import { ProfileBadge } from '../profiles/ProfileBadge'
import { PrivacyCard } from '../privacy/PrivacyCard'
import { useAuthenticatedSession } from '../session/SessionContext'
import { updateAccount } from './accountApi'
import { TIMEZONE_OPTIONS } from './timezones'
import styles from './ProfilePage.module.css'

const ACCOUNT_FIELDS = ['name', 'city', 'phone', 'platforms', 'timezone'] as const
const PLATFORM_OPTIONS = PLATFORMS.map((value) => ({ value, label: PLATFORM_LABELS[value] }))

/** Meu perfil (M13): dados do motorista e perfis de veículo separados. */
export function ProfilePage() {
  return (
    <>
      <PageHeader title="Meu perfil" subtitle="Dados do motorista e alternância entre perfis" />
      <div className={styles.layout}>
        <DriverDataCard />
        <VehicleProfilesCard />
        <PrivacyCard />
      </div>
    </>
  )
}

function DriverDataCard() {
  const { user, tenant, applyAccount } = useAuthenticatedSession()
  const { notify } = useToast()
  const [values, setValues] = useState<AccountInput>({
    name: user.name,
    city: tenant.city,
    phone: user.phone ? formatPhone(user.phone) : '',
    platforms: tenant.platforms,
    timezone: tenant.timezone,
  })
  const [errors, setErrors] = useState<Partial<Record<(typeof ACCOUNT_FIELDS)[number], string>>>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setSaving(true)
    setErrors({})
    setFormError(null)
    try {
      const phone = values.phone?.trim() || null
      const context = await updateAccount({ ...values, city: values.city?.trim() || null, phone })
      applyAccount(context, { name: values.name.trim(), phone })
      notify('Dados salvos!')
    } catch (caught) {
      const apiError = caught instanceof ApiError ? caught : ApiError.network()
      if (apiError.isValidation) setErrors(fieldErrors(apiError, ACCOUNT_FIELDS))
      else setFormError(apiError.message)
    } finally {
      setSaving(false)
    }
  }

  return (
    <Card title="Dados do motorista" titleId="driver-data-title">
      <form
        className={styles.form}
        onSubmit={handleSubmit}
        noValidate
        aria-label="Dados do motorista"
      >
        {formError && <Alert tone="danger">{formError}</Alert>}
        <div className={styles.grid}>
          <TextField
            label="Nome"
            autoComplete="name"
            value={values.name}
            onChange={(event) => setValues({ ...values, name: event.target.value })}
            error={errors.name}
          />
          <TextField
            label="Cidade"
            autoComplete="address-level2"
            placeholder="Ex.: São Paulo"
            value={values.city ?? ''}
            onChange={(event) => setValues({ ...values, city: event.target.value })}
            error={errors.city}
          />
          <TextField
            label="Telefone/WhatsApp (opcional)"
            type="tel"
            autoComplete="tel-national"
            inputMode="tel"
            placeholder="(11) 91234-5678"
            hint="Fixo ou celular com DDD. Usado só para contato sobre a sua conta."
            value={values.phone ?? ''}
            onChange={(event) => setValues({ ...values, phone: event.target.value })}
            error={errors.phone}
          />
        </div>
        <CheckboxChips<Platform>
          legend="Plataformas que você usa"
          options={PLATFORM_OPTIONS}
          values={values.platforms}
          onChange={(platforms) => setValues({ ...values, platforms })}
          error={errors.platforms}
        />
        <SelectField
          label="Fuso horário de trabalho"
          options={TIMEZONE_OPTIONS}
          value={values.timezone}
          onChange={(timezone) => setValues({ ...values, timezone })}
          hint="Define o que é “hoje” na Meta do Dia e nos lançamentos."
          error={errors.timezone}
        />
        <div className={styles.actions}>
          <Button type="submit" icon="check" loading={saving}>
            Salvar dados
          </Button>
        </div>
      </form>
    </Card>
  )
}

function VehicleProfilesCard() {
  const { profiles, activeProfile, selectProfile, addProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const [creating, setCreating] = useState<ProfileType | null>(null)

  async function handleAdd(type: ProfileType) {
    setCreating(type)
    try {
      await addProfile(type)
      notify(`Perfil ${PROFILE_LABELS[type]} ativado.`)
    } catch (error) {
      notify(
        error instanceof ApiError ? error.message : 'Não foi possível criar o perfil.',
        'error',
      )
    } finally {
      setCreating(null)
    }
  }

  return (
    <Card title="Perfis de veículo" titleId="vehicle-profiles-title">
      <p className={styles.note}>
        Cada perfil tem ganhos, custos, metas e Meta do Dia separados — nada é misturado entre carro
        próprio e alugado.
      </p>
      <ul className={styles.profiles}>
        {PROFILE_TYPES.map((type) => {
          const profile = profiles.find((item) => item.profile_type === type)
          const isActive = profile?.id === activeProfile.id

          return (
            <li key={type} className={`${styles.profile} ${isActive ? styles.active : ''}`}>
              <div className={styles.profileHeader}>
                <ProfileBadge type={type} />
                {isActive && <span className={styles.activeTag}>Ativo</span>}
              </div>
              <p className={styles.description}>{PROFILE_DESCRIPTIONS[type]}</p>
              {profile === undefined ? (
                <Button
                  variant="ghost"
                  icon="plus"
                  loading={creating === type}
                  onClick={() => void handleAdd(type)}
                >
                  Criar perfil
                </Button>
              ) : (
                !isActive && (
                  <Button
                    variant="ghost"
                    onClick={() => {
                      selectProfile(profile.id)
                      notify(`Perfil ${PROFILE_LABELS[type]} ativado.`)
                    }}
                  >
                    Usar este perfil
                  </Button>
                )
              )}
            </li>
          )
        })}
      </ul>
    </Card>
  )
}
