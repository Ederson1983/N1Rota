import { Link } from 'react-router'
import { Card } from '../../components/ui/Card'
import type { MonthlySummary } from '../../lib/api/contracts'
import { formatCurrency } from '../../lib/format'
import styles from './BalanceCard.module.css'

/** "Balanço completo" do Rota Livre: entradas, saídas do mês e saldo final. */
export function BalanceCard({ summary }: { summary: MonthlySummary }) {
  const { results } = summary
  const positive = Number(results.final_balance) >= 0
  const overdue = summary.debts.overdue_count + summary.personal_expenses.overdue_count
  const outflows: Array<{ label: string; value: string; to: string }> = [
    { label: 'Custos operacionais', value: summary.costs.amount_total, to: '/custos' },
    { label: 'Manutenção', value: summary.vehicle.maintenance_total, to: '/manutencao' },
    { label: 'Aluguel pago', value: summary.vehicle.rental_paid_total, to: '/aluguel' },
    { label: 'Despesas pessoais', value: summary.personal_expenses.planned_total, to: '/despesas' },
    { label: 'Parcelas de dívidas', value: summary.debts.month_due_total, to: '/dividas' },
  ].filter((row) => Number(row.value) > 0)

  return (
    <Card title="Balanço do mês" titleId="dashboard-balance-title">
      <div className={styles.columns}>
        <div>
          <p className={styles.heading}>Entradas</p>
          <dl>
            <div className={styles.row}>
              <dt>Recebido (líquido)</dt>
              <dd className={`${styles.in} tabular`}>{formatCurrency(results.received_net)}</dd>
            </div>
          </dl>
        </div>
        <div>
          <p className={styles.heading}>Saídas</p>
          {outflows.length === 0 ? (
            <p className={styles.muted}>Nenhuma saída lançada neste mês.</p>
          ) : (
            <dl>
              {outflows.map((row) => (
                <div key={row.label} className={styles.row}>
                  <dt>
                    <Link to={row.to}>{row.label}</Link>
                  </dt>
                  <dd className={`${styles.out} tabular`}>{formatCurrency(row.value)}</dd>
                </div>
              ))}
            </dl>
          )}
        </div>
      </div>
      <div className={styles.final}>
        <span>Saldo final</span>
        <strong className={`tabular ${positive ? styles.in : styles.out}`}>
          {formatCurrency(results.final_balance)}
        </strong>
      </div>
      {overdue > 0 && (
        <p className={styles.warning}>
          {overdue === 1
            ? 'Há 1 conta vencida sem pagamento.'
            : `Há ${overdue} contas vencidas sem pagamento.`}
        </p>
      )}
    </Card>
  )
}
