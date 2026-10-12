import type { ReactNode } from 'react'
import type { ApiError } from '../../lib/api/ApiError'
import { Alert } from './Alert'
import { Button } from './Button'
import { Icon, type IconName } from '../icons/Icon'
import styles from './StatusViews.module.css'

export function LoadingState({ label = 'Carregando…' }: { label?: string }) {
  return (
    <div className={styles.loading} role="status" aria-live="polite">
      <span className={styles.spinner} aria-hidden="true" />
      <span>{label}</span>
    </div>
  )
}

interface EmptyStateProps {
  icon: IconName
  title: string
  description?: string
  action?: ReactNode
}

export function EmptyState({ icon, title, description, action }: EmptyStateProps) {
  return (
    <div className={styles.empty}>
      <span className={styles.emptyIcon}>
        <Icon name={icon} size={22} />
      </span>
      <p className={styles.emptyTitle}>{title}</p>
      {description && <p className={styles.emptyDescription}>{description}</p>}
      {action}
    </div>
  )
}

interface ErrorStateProps {
  error: ApiError
  onRetry?: () => void
}

export function ErrorState({ error, onRetry }: ErrorStateProps) {
  return (
    <Alert
      tone="danger"
      title="Não foi possível carregar"
      action={
        onRetry && (
          <Button variant="ghost" onClick={onRetry}>
            Tentar novamente
          </Button>
        )
      }
    >
      {error.message}
      {error.correlationId && (
        <span className={styles.reference}> Código de suporte: {error.correlationId}</span>
      )}
    </Alert>
  )
}
