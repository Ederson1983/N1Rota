import { formatCurrency } from '../../lib/format'
import type { OfferPlan } from './salesApi'
import styles from './Funnel.module.css'

/** Plano e valor vindos do servidor (nunca calculados no navegador). */
export function PlanSummary({ plan }: { plan: OfferPlan }) {
  return (
    <div className={styles.planBox}>
      <span className={styles.planName}>{plan.name}</span>
      <span>
        <span className={`${styles.planPrice} tabular`}>{formatCurrency(plan.price_amount)}</span>{' '}
        <span className={styles.planInterval}>
          /{plan.billing_interval === 'year' ? 'ano' : 'mês'}
        </span>
      </span>
      {plan.is_test && (
        <span className={styles.planNote}>
          Plano fictício de testes: o pagamento é simulado e nada é cobrado.
        </span>
      )}
    </div>
  )
}
