import { useCallback, useState } from 'react'
import listStyles from '../../components/data/RecordList.module.css'
import { PageHeader } from '../../components/layout/PageHeader'
import layout from '../../components/layout/RecordPage.module.css'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { Kpi } from '../../components/ui/Kpi'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { StatusBadge } from '../../components/ui/StatusBadge'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type {
  PersonalExpenseInput,
  PersonalExpenseMonthItem,
  PersonalExpensesMonth,
} from '../../lib/api/contracts'
import { formatCurrency, formatShortDate } from '../../lib/format'
import { groupBy } from '../../lib/groupBy'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { PERSONAL_CATEGORY_LABELS } from '../catalogLabels'
import { useAuthenticatedSession } from '../session/SessionContext'
import { PersonalExpenseForm } from './PersonalExpenseForm'
import {
  deletePersonalExpense,
  listPersonalExpenses,
  savePersonalExpense,
  setPersonalExpensePaid,
} from './personalExpensesApi'
import styles from './PersonalExpensesPage.module.css'

const MONTH_LENGTH = 7

/** Despesas pessoais (M06): tudo que você gasta para viver, separado dos custos do trabalho. */
export function PersonalExpensesPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)
  const [refreshToken, setRefreshToken] = useState(0)
  const [editing, setEditing] = useState<PersonalExpenseMonthItem | null>(null)
  const [formKey, setFormKey] = useState(0)
  const [pendingDelete, setPendingDelete] = useState<PersonalExpenseMonthItem | null>(null)
  const [busyId, setBusyId] = useState<string | null>(null)

  const loader = useCallback(
    (signal: AbortSignal) => listPersonalExpenses(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const resource = useApiResource(loader, refreshToken)
  const refresh = () => setRefreshToken((token) => token + 1)

  async function handleSave(input: PersonalExpenseInput) {
    await savePersonalExpense(activeProfile.id, input, editing?.id)
    notify(editing ? 'Despesa atualizada!' : 'Despesa adicionada!')
    setEditing(null)
    setFormKey((key) => key + 1)
    refresh()
  }

  async function togglePaid(item: PersonalExpenseMonthItem) {
    setBusyId(item.id)
    try {
      await setPersonalExpensePaid(activeProfile.id, item.id, month, item.payment === null)
      notify(item.payment === null ? 'Pagamento registrado.' : 'Pagamento desfeito.')
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível atualizar.', 'error')
    } finally {
      setBusyId(null)
    }
  }

  async function confirmDelete() {
    if (pendingDelete === null) return
    try {
      await deletePersonalExpense(activeProfile.id, pendingDelete.id)
      notify('Despesa excluída.')
      setPendingDelete(null)
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível excluir.', 'error')
    }
  }

  return (
    <>
      <PageHeader
        title="Despesas pessoais"
        subtitle="Tudo que você gasta para viver — separado dos custos do trabalho"
        actions={<MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />}
      />

      {resource.isLoading ? (
        <LoadingState label="Carregando despesas…" />
      ) : resource.error || resource.data === null ? (
        <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
      ) : (
        <div className={layout.layout}>
          <div className={layout.formColumn}>
            <Card
              title={editing ? 'Editar despesa' : 'Adicionar despesa'}
              titleId="personal-form-title"
            >
              <PersonalExpenseForm
                key={`${activeProfile.id}-${formKey}-${editing?.id ?? 'new'}`}
                catalog={resource.data.catalog}
                month={month}
                editing={editing}
                onSubmit={handleSave}
                onCancel={
                  editing
                    ? () => {
                        setEditing(null)
                        setFormKey((key) => key + 1)
                      }
                    : undefined
                }
              />
            </Card>
          </div>

          <div className={layout.historyColumn}>
            <Summary summary={resource.data.summary} />
            <Card title="Suas despesas do mês" titleId="personal-list-title">
              <ExpenseGroups
                items={resource.data.data}
                busyId={busyId}
                onTogglePaid={(item) => void togglePaid(item)}
                onEdit={(item) => {
                  setEditing(item)
                  setFormKey((key) => key + 1)
                }}
                onDelete={setPendingDelete}
              />
            </Card>
          </div>
        </div>
      )}

      <ConfirmDialog
        open={pendingDelete !== null}
        title="Excluir despesa?"
        description="A despesa deixa de valer em todos os meses. Pagamentos registrados são removidos junto."
        confirmLabel="Excluir"
        onConfirm={() => void confirmDelete()}
        onCancel={() => setPendingDelete(null)}
      />
    </>
  )
}

function Summary({ summary }: { summary: PersonalExpensesMonth['summary'] }) {
  return (
    <div className={styles.kpis}>
      <Kpi label="Previsto no mês" value={formatCurrency(summary.planned_total)} tone="amber" />
      <Kpi label="Pago" value={formatCurrency(summary.paid_total)} tone="green" />
      <Kpi label="A pagar" value={formatCurrency(summary.pending_total)} />
      <Kpi
        label="Vencido"
        value={formatCurrency(summary.overdue_total)}
        detail={summary.overdue_count > 0 ? `${summary.overdue_count} em atraso` : 'nada em atraso'}
        tone={summary.overdue_count > 0 ? 'red' : 'neutral'}
      />
    </div>
  )
}

interface ExpenseGroupsProps {
  items: PersonalExpenseMonthItem[]
  busyId: string | null
  onTogglePaid(item: PersonalExpenseMonthItem): void
  onEdit(item: PersonalExpenseMonthItem): void
  onDelete(item: PersonalExpenseMonthItem): void
}

function ExpenseGroups({ items, busyId, onTogglePaid, onEdit, onDelete }: ExpenseGroupsProps) {
  if (items.length === 0) {
    return (
      <EmptyState
        icon="home"
        title="Nenhuma despesa neste mês"
        description="Adicione seus gastos fixos mensais: moradia, contas, mercado…"
      />
    )
  }

  const groups = groupBy(items, (item) => item.category)

  return (
    <div className={styles.groups}>
      {[...groups.entries()].map(([category, rows]) => (
        <section key={category} aria-label={PERSONAL_CATEGORY_LABELS[category]}>
          <h3 className={styles.groupTitle}>{PERSONAL_CATEGORY_LABELS[category]}</h3>
          <ul className={listStyles.list}>
            {rows.map((item) => (
              <li key={item.id} className={listStyles.item}>
                <div className={listStyles.main}>
                  <div>
                    <p className={listStyles.date}>
                      {item.subcategory}
                      {item.description && (
                        <span className={styles.description}> — {item.description}</span>
                      )}
                    </p>
                    <p className={listStyles.meta}>
                      Vence {formatShortDate(item.due_date)} ·{' '}
                      {item.is_recurring ? 'Recorrente' : 'Pontual'}
                      {item.expense_type === 'variable' && ' · Variável'}
                      <StatusBadge status={item.status} />
                    </p>
                  </div>
                  <p className={`${listStyles.total} ${listStyles.totalNegative} tabular`}>
                    {formatCurrency(item.amount)}
                  </p>
                </div>
                <div className={listStyles.actions}>
                  <Button
                    variant={item.payment ? 'subtle' : 'success'}
                    icon={item.payment ? 'close' : 'check'}
                    loading={busyId === item.id}
                    onClick={() => onTogglePaid(item)}
                  >
                    {item.payment ? 'Desfazer pagamento' : 'Marcar como pago'}
                  </Button>
                  <Button variant="subtle" icon="edit" onClick={() => onEdit(item)}>
                    Editar<span className="visually-hidden"> {item.subcategory}</span>
                  </Button>
                  <Button variant="subtle" icon="trash" onClick={() => onDelete(item)}>
                    Excluir<span className="visually-hidden"> {item.subcategory}</span>
                  </Button>
                </div>
              </li>
            ))}
          </ul>
        </section>
      ))}
    </div>
  )
}
