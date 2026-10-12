import styles from './Kpi.module.css'

type Tone = 'green' | 'amber' | 'red' | 'blue' | 'neutral'

interface KpiProps {
  label: string
  value: string
  detail?: string
  tone?: Tone
}

/** Indicador do Dashboard (classe .kpi do original). */
export function Kpi({ label, value, detail, tone = 'neutral' }: KpiProps) {
  return (
    <div className={`${styles.kpi} ${styles[tone]}`}>
      <p className={styles.label}>{label}</p>
      <p className={`${styles.value} tabular`}>{value}</p>
      {detail && <p className={styles.detail}>{detail}</p>}
    </div>
  )
}
