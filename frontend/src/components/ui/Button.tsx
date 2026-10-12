import type { ButtonHTMLAttributes, ReactNode } from 'react'
import { Icon, type IconName } from '../icons/Icon'
import styles from './Button.module.css'

type Variant = 'primary' | 'ghost' | 'danger' | 'success' | 'subtle'

interface ButtonProps extends ButtonHTMLAttributes<HTMLButtonElement> {
  variant?: Variant
  icon?: IconName
  fullWidth?: boolean
  loading?: boolean
  children?: ReactNode
}

/** Botões com as variantes do original (btn-am, btn-gh, btn-rd, btn-gr). */
export function Button({
  variant = 'primary',
  icon,
  fullWidth = false,
  loading = false,
  disabled,
  className,
  children,
  type = 'button',
  ...props
}: ButtonProps) {
  const classes = [styles.button, styles[variant], fullWidth && styles.fullWidth, className]
    .filter(Boolean)
    .join(' ')

  return (
    <button
      type={type}
      className={classes}
      disabled={disabled || loading}
      aria-busy={loading || undefined}
      {...props}
    >
      {loading ? (
        <span className={styles.spinner} aria-hidden="true" />
      ) : (
        icon && <Icon name={icon} />
      )}
      {children}
    </button>
  )
}
