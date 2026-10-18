import styles from '../../components/data/RecordList.module.css'
import { Button } from '../../components/ui/Button'
import type { OperatingExpense } from '../../lib/api/contracts'
import { formatCurrency, formatShortDate } from '../../lib/format'
import { COST_CATEGORY_LABELS, INSURANCE_PERIOD_LABELS } from './labels'

interface CostListProps {
  expenses: OperatingExpense[]
  onEdit(expense: OperatingExpense): void
  onDelete(expense: OperatingExpense): void
}

const LITERS_FORMATTER = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 3 })

export function CostList({ expenses, onEdit, onDelete }: CostListProps) {
  return (
    <ul className={styles.list} aria-label="Custos do mês">
      {expenses.map((expense) => {
        const label = `${COST_CATEGORY_LABELS[expense.category]} de ${formatShortDate(expense.expense_date)}`

        return (
          <li key={expense.id} className={styles.item}>
            <div className={styles.main}>
              <div>
                <p className={styles.date}>{formatShortDate(expense.expense_date)}</p>
                <p className={styles.meta}>
                  {COST_CATEGORY_LABELS[expense.category]}
                  {expense.description && <span>· {expense.description}</span>}
                </p>
              </div>
              <p className={`${styles.total} ${styles.totalNegative} tabular`}>
                {formatCurrency(expense.amount)}
              </p>
            </div>

            {expense.fuel_liters !== null && (
              <dl className={styles.details}>
                <div className={styles.detail}>
                  <dt>Litros</dt>
                  <dd className="tabular">
                    {LITERS_FORMATTER.format(Number(expense.fuel_liters))} L
                  </dd>
                </div>
              </dl>
            )}

            {expense.insurance !== null && expense.insurance_period !== null && (
              <dl className={styles.details} aria-label="Referência do seguro">
                <div className={styles.detail}>
                  <dt>Seguro</dt>
                  <dd>
                    {INSURANCE_PERIOD_LABELS[expense.insurance_period]}
                    {expense.installments_count !== null
                      ? ` · parcela ${expense.installment_number} de ${expense.installments_count}`
                      : expense.insurance_period === 'annual'
                        ? ' · à vista'
                        : ''}
                  </dd>
                </div>
                {expense.insurance_period === 'annual' && (
                  <>
                    <div className={styles.detail}>
                      <dt>Total do seguro (referência)</dt>
                      <dd className="tabular">{formatCurrency(expense.insurance.cycle_total)}</dd>
                    </div>
                    <div className={styles.detail}>
                      <dt>Equivalente mensal (planejamento)</dt>
                      <dd className="tabular">
                        {formatCurrency(expense.insurance.monthly_equivalent)}/mês
                      </dd>
                    </div>
                  </>
                )}
                {expense.insurance.remaining_installments !== null &&
                  expense.insurance.remaining_installments > 0 && (
                    <div className={styles.detail}>
                      <dt>Parcelas restantes (informativo)</dt>
                      <dd>
                        {expense.insurance.remaining_installments === 1
                          ? '1 parcela'
                          : `${expense.insurance.remaining_installments} parcelas`}
                      </dd>
                    </div>
                  )}
              </dl>
            )}

            <div className={styles.actions}>
              <Button variant="subtle" icon="edit" onClick={() => onEdit(expense)}>
                Editar<span className="visually-hidden"> {label}</span>
              </Button>
              <Button variant="subtle" icon="trash" onClick={() => onDelete(expense)}>
                Excluir<span className="visually-hidden"> {label}</span>
              </Button>
            </div>
          </li>
        )
      })}
    </ul>
  )
}
