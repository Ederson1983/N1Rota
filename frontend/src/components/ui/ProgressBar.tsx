import styles from './ProgressBar.module.css'

export type ProgressTone = 'green' | 'amber' | 'red' | 'blue' | 'purple' | 'teal'

const FULL = 100

interface ProgressBarProps {
  /** Percentual calculado pelo servidor; pode passar de 100. */
  percent: number
  label: string
  tone?: ProgressTone
  size?: 'md' | 'lg'
}

/** Barra de progresso do Rota Livre com semântica de progressbar. */
export function ProgressBar({ percent, label, tone = 'amber', size = 'md' }: ProgressBarProps) {
  const width = Math.min(FULL, Math.max(0, percent))

  return (
    <div
      className={`${styles.track} ${styles[size]}`}
      role="progressbar"
      aria-label={label}
      aria-valuemin={0}
      aria-valuemax={FULL}
      aria-valuenow={Math.round(width)}
      aria-valuetext={`${percent}%`}
    >
      <div className={`${styles.fill} ${styles[tone]}`} style={{ width: `${width}%` }} />
    </div>
  )
}
