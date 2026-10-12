import type { ReactNode } from 'react'
import styles from './Card.module.css'

interface CardProps {
  title?: string
  /** Ação no cabeçalho do card (ex.: navegação de mês). */
  actions?: ReactNode
  children: ReactNode
  className?: string
  as?: 'section' | 'div'
  titleId?: string
}

export function Card({ title, actions, children, className, as = 'section', titleId }: CardProps) {
  const Element = as

  return (
    <Element
      className={[styles.card, className].filter(Boolean).join(' ')}
      aria-labelledby={title && titleId ? titleId : undefined}
    >
      {(title || actions) && (
        <header className={styles.header}>
          {title && (
            <h2 className={styles.title} id={titleId}>
              {title}
            </h2>
          )}
          {actions}
        </header>
      )}
      {children}
    </Element>
  )
}
