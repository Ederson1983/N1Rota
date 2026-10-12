import { capitalize, formatMonth, shiftMonth } from '../../lib/format'
import { Icon } from '../icons/Icon'
import styles from './MonthNavigator.module.css'

interface MonthNavigatorProps {
  month: string
  /** Competência máxima navegável (mês corrente do tenant). */
  maxMonth: string
  onChange(month: string): void
}

export function MonthNavigator({ month, maxMonth, onChange }: MonthNavigatorProps) {
  const isCurrent = month >= maxMonth

  return (
    <div className={styles.navigator}>
      <button
        type="button"
        className={styles.arrow}
        onClick={() => onChange(shiftMonth(month, -1))}
        aria-label="Mês anterior"
      >
        <Icon name="chevronLeft" />
      </button>
      <span className={styles.label} aria-live="polite">
        {capitalize(formatMonth(month))}
      </span>
      <button
        type="button"
        className={styles.arrow}
        onClick={() => onChange(shiftMonth(month, 1))}
        disabled={isCurrent}
        aria-label="Próximo mês"
      >
        <Icon name="chevronRight" />
      </button>
    </div>
  )
}
