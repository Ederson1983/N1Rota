import { Button } from '../../components/ui/Button'
import type { Earning } from '../../lib/api/contracts'
import {
  formatCurrency,
  formatDistance,
  formatDuration,
  formatInteger,
  formatShortDate,
} from '../../lib/format'
import { PLATFORM_LABELS, SHIFT_LABELS } from './labels'
import styles from '../../components/data/RecordList.module.css'

interface EarningListProps {
  earnings: Earning[]
  onEdit(earning: Earning): void
  onDelete(earning: Earning): void
}

/**
 * Lançamentos do mês em cartões empilhados — substitui a tabela larga do
 * original, que exigia rolagem horizontal em telas pequenas.
 */
export function EarningList({ earnings, onEdit, onDelete }: EarningListProps) {
  return (
    <ul className={styles.list} aria-label="Ganhos do mês">
      {earnings.map((earning) => (
        <li key={earning.id} className={styles.item}>
          <div className={styles.main}>
            <div>
              <p className={styles.date}>{formatShortDate(earning.work_date)}</p>
              <p className={styles.meta}>
                {PLATFORM_LABELS[earning.platform]} · {SHIFT_LABELS[earning.shift]}
                {earning.amount_basis === 'gross' && <span className={styles.basisTag}>Bruto</span>}
              </p>
            </div>
            <p className={`${styles.total} tabular`}>{formatCurrency(earning.received_total)}</p>
          </div>

          <dl className={styles.details}>
            {Number(earning.tips) > 0 && (
              <Detail label="Gorjetas" value={formatCurrency(earning.tips)} />
            )}
            {earning.rides_count > 0 && (
              <Detail label="Corridas" value={formatInteger(earning.rides_count)} />
            )}
            {Number(earning.distance_km) > 0 && (
              <Detail label="Km" value={formatDistance(earning.distance_km)} />
            )}
            {earning.worked_minutes > 0 && (
              <Detail label="Tempo" value={formatDuration(earning.worked_minutes)} />
            )}
          </dl>

          <div className={styles.actions}>
            <Button variant="subtle" icon="edit" onClick={() => onEdit(earning)}>
              Editar
              <span className="visually-hidden">
                {' '}
                ganho de {formatShortDate(earning.work_date)}
              </span>
            </Button>
            <Button variant="subtle" icon="trash" onClick={() => onDelete(earning)}>
              Excluir
              <span className="visually-hidden">
                {' '}
                ganho de {formatShortDate(earning.work_date)}
              </span>
            </Button>
          </div>
        </li>
      ))}
    </ul>
  )
}

function Detail({ label, value }: { label: string; value: string }) {
  return (
    <div className={styles.detail}>
      <dt>{label}</dt>
      <dd className="tabular">{value}</dd>
    </div>
  )
}
