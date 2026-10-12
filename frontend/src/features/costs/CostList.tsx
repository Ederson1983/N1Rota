import styles from '../../components/data/RecordList.module.css'
import { Button } from '../../components/ui/Button'
import type { OperatingExpense } from '../../lib/api/contracts'
import { formatCurrency, formatShortDate } from '../../lib/format'
import { COST_CATEGORY_LABELS } from './labels'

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
