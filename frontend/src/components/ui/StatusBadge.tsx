import type { PaymentStatus } from '../../lib/api/contracts'
import { Icon, type IconName } from '../icons/Icon'
import styles from './StatusBadge.module.css'

const PRESENTATION: Record<PaymentStatus | 'soon', { label: string; icon: IconName }> = {
  paid: { label: 'Pago', icon: 'check' },
  pending: { label: 'Pendente', icon: 'dailyTarget' },
  overdue: { label: 'Vencido', icon: 'alert' },
  soon: { label: 'Próxima', icon: 'dailyTarget' },
}

/** Situação de pagamento com ícone + texto (nunca só cor). */
export function StatusBadge({ status, label }: { status: PaymentStatus | 'soon'; label?: string }) {
  const presentation = PRESENTATION[status]

  return (
    <span className={`${styles.badge} ${styles[status]}`}>
      <Icon name={presentation.icon} size={12} />
      {label ?? presentation.label}
    </span>
  )
}
