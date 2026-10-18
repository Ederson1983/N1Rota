import { useCallback, useState } from 'react'
import { PageHeader } from '../../components/layout/PageHeader'
import layout from '../../components/layout/RecordPage.module.css'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { Kpi } from '../../components/ui/Kpi'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { ProgressBar } from '../../components/ui/ProgressBar'
import { StatusBadge } from '../../components/ui/StatusBadge'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { Debt, DebtInput, DebtsSummary } from '../../lib/api/contracts'
import { formatCurrency, formatShortDate } from '../../lib/format'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useAuthenticatedSession } from '../session/SessionContext'
import { DebtForm } from './DebtForm'
import { createDebt, deleteDebt, listDebts, setInstallmentPaid, updateDebt } from './debtsApi'
import styles from './DebtsPage.module.css'

const MONTH_LENGTH = 7

/** Dívidas e parcelas (M07). */
export function DebtsPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)
  const [refreshToken, setRefreshToken] = useState(0)
  const [editing, setEditing] = useState<Debt | null>(null)
  const [formKey, setFormKey] = useState(0)
  const [pendingDelete, setPendingDelete] = useState<Debt | null>(null)

  const loader = useCallback(
    (signal: AbortSignal) => listDebts(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const resource = useApiResource(loader, refreshToken)
  const refresh = () => setRefreshToken((token) => token + 1)
  const resetForm = () => {
    setEditing(null)
    setFormKey((key) => key + 1)
  }

  async function handleCreate(input: DebtInput) {
    await createDebt(activeProfile.id, input)
    notify(`Dívida adicionada com ${input.installments_count} parcelas.`)
    resetForm()
    refresh()
  }

  async function handleUpdate(input: Pick<DebtInput, 'description' | 'creditor'>) {
    if (editing === null) return
    await updateDebt(activeProfile.id, editing.id, input)
    notify('Dívida atualizada!')
    resetForm()
    refresh()
  }

  async function toggleInstallment(debt: Debt, number: number, paid: boolean) {
    try {
      const updated = await setInstallmentPaid(activeProfile.id, debt.id, number, paid)
      notify(
        updated.remaining_count === 0
          ? 'Dívida quitada!'
          : paid
            ? 'Parcela paga!'
            : 'Pagamento desfeito.',
      )
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível atualizar.', 'error')
    }
  }

  async function confirmDelete() {
    if (pendingDelete === null) return
    try {
      await deleteDebt(activeProfile.id, pendingDelete.id)
      notify('Dívida excluída.')
      setPendingDelete(null)
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível excluir.', 'error')
    }
  }

  return (
    <>
      <PageHeader
        title="Dívidas & parcelas"
        subtitle="Acompanhe suas dívidas, vencimentos e o saldo que falta pagar"
        actions={<MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />}
      />

      <div className={layout.layout}>
        <div className={layout.formColumn}>
          <Card title={editing ? 'Editar dívida' : 'Adicionar dívida'} titleId="debt-form-title">
            <DebtForm
              key={`${activeProfile.id}-${formKey}`}
              today={tenant.today}
              editing={editing}
              onCreate={handleCreate}
              onUpdate={handleUpdate}
              onCancel={editing ? resetForm : undefined}
            />
          </Card>
        </div>

        <div className={layout.historyColumn}>
          {resource.isLoading ? (
            <LoadingState label="Carregando dívidas…" />
          ) : resource.error || resource.data === null ? (
            <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
          ) : (
            <>
              <Summary summary={resource.data.summary} />
              {resource.data.data.length === 0 ? (
                <Card>
                  <EmptyState
                    icon="card"
                    title="Nenhuma dívida cadastrada"
                    description="Cadastre financiamentos, cartões e empréstimos para acompanhar as parcelas."
                  />
                </Card>
              ) : (
                resource.data.data.map((debt) => (
                  <DebtCard
                    key={debt.id}
                    debt={debt}
                    onToggle={(number, paid) => void toggleInstallment(debt, number, paid)}
                    onEdit={() => {
                      setEditing(debt)
                      setFormKey((key) => key + 1)
                    }}
                    onDelete={() => setPendingDelete(debt)}
                  />
                ))
              )}
            </>
          )}
        </div>
      </div>

      <ConfirmDialog
        open={pendingDelete !== null}
        title="Excluir dívida?"
        description="A dívida e todas as parcelas deixam de aparecer na Meta do Dia, no Dashboard e nos relatórios."
        confirmLabel="Excluir"
        onConfirm={() => void confirmDelete()}
        onCancel={() => setPendingDelete(null)}
      />
    </>
  )
}

function Summary({ summary }: { summary: DebtsSummary }) {
  return (
    <div className={styles.kpis}>
      <Kpi
        label="Parcelas do mês"
        value={formatCurrency(summary.month_due_total)}
        detail={`${summary.month_paid_count} de ${summary.month_due_count} pagas`}
        tone="amber"
      />
      <Kpi label="Pago no mês" value={formatCurrency(summary.month_paid_total)} tone="green" />
      <Kpi label="Saldo devedor" value={formatCurrency(summary.outstanding_balance)} />
      <Kpi
        label="Vencidas"
        value={formatCurrency(summary.overdue_total)}
        detail={
          summary.overdue_count > 0
            ? `${summary.overdue_count} parcelas em atraso`
            : 'nada em atraso'
        }
        tone={summary.overdue_count > 0 ? 'red' : 'neutral'}
      />
    </div>
  )
}

interface DebtCardProps {
  debt: Debt
  onToggle(number: number, paid: boolean): void
  onEdit(): void
  onDelete(): void
}

function DebtCard({ debt, onToggle, onEdit, onDelete }: DebtCardProps) {
  const [expanded, setExpanded] = useState(false)
  const installments = debt.installments ?? []
  const next = installments.find((item) => item.paid_at === null)
  const settled = debt.remaining_count === 0

  return (
    <Card as="div" className={settled ? styles.settled : undefined}>
      <div className={styles.header}>
        <div>
          <h3 className={styles.title}>{debt.description}</h3>
          <p className={styles.meta}>
            {debt.creditor ?? 'Sem credor'} · {debt.installments_count}×{' '}
            {formatCurrency(debt.installment_amount)}
          </p>
        </div>
        <div className={styles.amounts}>
          <p className={`${styles.balance} tabular`}>{formatCurrency(debt.remaining_balance)}</p>
          <p className={styles.meta}>restante de {formatCurrency(debt.total_amount)}</p>
        </div>
      </div>

      <div className={styles.progress}>
        <div className={styles.progressLabel}>
          <span>
            {debt.paid_count}/{debt.installments_count} parcelas pagas
          </span>
          <span>{debt.progress_percent}%</span>
        </div>
        <ProgressBar
          percent={debt.progress_percent}
          tone={settled ? 'green' : 'amber'}
          label={`Progresso de ${debt.description}`}
        />
      </div>

      <div className={styles.actions}>
        {settled ? (
          <StatusBadge status="paid" label="Quitada" />
        ) : (
          next && (
            <Button variant="success" icon="check" onClick={() => onToggle(next.number, true)}>
              Pagar parcela {next.number} · {formatShortDate(next.due_date)}
            </Button>
          )
        )}
        {debt.overdue_count > 0 && (
          <StatusBadge
            status="overdue"
            label={debt.overdue_count === 1 ? '1 vencida' : `${debt.overdue_count} vencidas`}
          />
        )}
        <span className={styles.spacer} />
        <Button
          variant="subtle"
          aria-expanded={expanded}
          onClick={() => setExpanded((value) => !value)}
        >
          {expanded ? 'Ocultar parcelas' : 'Ver parcelas'}
        </Button>
        <Button variant="subtle" icon="edit" onClick={onEdit}>
          Editar<span className="visually-hidden"> {debt.description}</span>
        </Button>
        <Button variant="subtle" icon="trash" onClick={onDelete}>
          Excluir<span className="visually-hidden"> {debt.description}</span>
        </Button>
      </div>

      {expanded && (
        <ul className={styles.installments} aria-label={`Parcelas de ${debt.description}`}>
          {installments.map((item) => (
            <li key={item.number} className={styles.installment}>
              <span className="tabular">{item.number}ª</span>
              <span>{formatShortDate(item.due_date)}</span>
              <span className="tabular">{formatCurrency(item.paid_amount ?? item.amount)}</span>
              <StatusBadge status={item.status} />
              <Button variant="subtle" onClick={() => onToggle(item.number, item.paid_at === null)}>
                {item.paid_at === null ? 'Pagar' : 'Desfazer'}
                <span className="visually-hidden"> parcela {item.number}</span>
              </Button>
            </li>
          ))}
        </ul>
      )}
    </Card>
  )
}
