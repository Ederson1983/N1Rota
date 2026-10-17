import { useCallback, useId, useRef, useState } from 'react'
import { Icon } from '../../components/icons/Icon'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { ProfileType } from '../../lib/api/contracts'
import { useDismiss } from '../../lib/hooks/useDismiss'
import { useAuthenticatedSession } from '../session/SessionContext'
import { PROFILE_LABELS, PROFILE_TYPES } from './labels'
import { ProfileBadge } from './ProfileBadge'
import styles from './ProfileSwitcher.module.css'

interface ProfileSwitcherProps {
  /** Alinhamento do painel: 'end' quando o gatilho fica à direita da tela. */
  align?: 'start' | 'end'
  /** No celular o "Sair" fica no menu (gaveta); o seletor do topo só troca perfil. */
  showSignOut?: boolean
}

/**
 * Identificação do motorista e troca entre perfis owner/renter
 * (equivalente ao bloco "trocar perfil →" da sidebar original).
 */
export function ProfileSwitcher({ align = 'start', showSignOut = true }: ProfileSwitcherProps) {
  const { user, profiles, activeProfile, selectProfile, addProfile, signOut } =
    useAuthenticatedSession()
  const { notify } = useToast()
  const [open, setOpen] = useState(false)
  const [creating, setCreating] = useState<ProfileType | null>(null)
  const panelId = useId()
  const containerRef = useRef<HTMLDivElement>(null)
  const close = useCallback(() => setOpen(false), [])

  useDismiss(containerRef, open, close)

  const missingTypes = PROFILE_TYPES.filter(
    (type) => !profiles.some((profile) => profile.profile_type === type),
  )

  async function handleAdd(type: ProfileType) {
    setCreating(type)
    try {
      await addProfile(type)
      notify(`Perfil ${PROFILE_LABELS[type]} ativado.`)
      setOpen(false)
    } catch (error) {
      notify(
        error instanceof ApiError ? error.message : 'Não foi possível criar o perfil.',
        'error',
      )
    } finally {
      setCreating(null)
    }
  }

  function handleSelect(profileId: string, type: ProfileType) {
    selectProfile(profileId)
    notify(`Perfil ${PROFILE_LABELS[type]} ativado.`)
    setOpen(false)
  }

  return (
    <div className={styles.switcher} ref={containerRef}>
      <button
        type="button"
        className={styles.trigger}
        aria-expanded={open}
        aria-controls={panelId}
        onClick={() => setOpen((value) => !value)}
      >
        <span className={styles.identity}>
          <span className={styles.name}>{user.name}</span>
          <ProfileBadge type={activeProfile.profile_type} />
        </span>
        <Icon name="chevronDown" className={open ? styles.chevronOpen : styles.chevron} />
        <span className="visually-hidden">
          {showSignOut ? 'Trocar perfil ou sair' : 'Trocar perfil'}
        </span>
      </button>

      {open && (
        <div id={panelId} className={`${styles.panel} ${align === 'end' ? styles.alignEnd : ''}`}>
          <p className={styles.panelTitle}>Perfil de veículo</p>
          <ul className={styles.options}>
            {profiles.map((profile) => {
              const isActive = profile.id === activeProfile.id
              return (
                <li key={profile.id}>
                  <button
                    type="button"
                    className={styles.option}
                    aria-pressed={isActive}
                    onClick={() => handleSelect(profile.id, profile.profile_type)}
                  >
                    <ProfileBadge type={profile.profile_type} />
                    {isActive && <span className={styles.activeTag}>Ativo</span>}
                  </button>
                </li>
              )
            })}
          </ul>

          {missingTypes.map((type) => (
            <button
              key={type}
              type="button"
              className={styles.add}
              disabled={creating !== null}
              onClick={() => void handleAdd(type)}
            >
              <Icon name="plus" size={16} />
              {creating === type ? 'Criando…' : `Adicionar perfil ${PROFILE_LABELS[type]}`}
            </button>
          ))}

          {showSignOut && (
            <>
              <div className={styles.divider} />
              <button type="button" className={styles.logout} onClick={() => void signOut()}>
                <Icon name="logout" size={16} />
                Sair
              </button>
            </>
          )}
        </div>
      )}
    </div>
  )
}
