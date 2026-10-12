import type { ReactNode } from 'react'
import { Icon, type IconName } from '../icons/Icon'
import styles from './Alert.module.css'

type Tone = 'info' | 'warning' | 'danger' | 'success'

const TONE_ICONS: Record<Tone, IconName> = {
  info: 'alert',
  warning: 'alert',
  danger: 'alert',
  success: 'check',
}

interface AlertProps {
  tone?: Tone
  title?: string
  children: ReactNode
  action?: ReactNode
}

/** Alertas translúcidos do original (alert-i/w/r/g), com ícone além da cor. */
export function Alert({ tone = 'info', title, children, action }: AlertProps) {
  const isUrgent = tone === 'danger' || tone === 'warning'

  return (
    <div className={`${styles.alert} ${styles[tone]}`} role={isUrgent ? 'alert' : 'status'}>
      <Icon name={TONE_ICONS[tone]} className={styles.icon} />
      <div className={styles.body}>
        {title && <p className={styles.title}>{title}</p>}
        <div>{children}</div>
        {action && <div className={styles.action}>{action}</div>}
      </div>
    </div>
  )
}
