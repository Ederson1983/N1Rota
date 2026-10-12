import { Icon } from '../../components/icons/Icon'
import type { ProfileType } from '../../lib/api/contracts'
import { PROFILE_LABELS } from './labels'
import styles from './ProfileBadge.module.css'

/** Badge do perfil: verde para carro próprio, azul para alugado (original). */
export function ProfileBadge({ type }: { type: ProfileType }) {
  return (
    <span className={`${styles.badge} ${styles[type]}`}>
      <Icon name={type === 'owner' ? 'key' : 'handshake'} size={12} />
      {PROFILE_LABELS[type]}
    </span>
  )
}
