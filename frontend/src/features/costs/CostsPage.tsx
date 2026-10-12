import { useCallback, useRef, useState } from 'react'
import { useLocation } from 'react-router'
import { PaginatedMonthList } from '../../components/data/PaginatedMonthList'
import { PageHeader } from '../../components/layout/PageHeader'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { FilterChips } from '../../components/ui/FilterChips'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { EmptyState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type {
  OperatingExpense,
  OperatingExpenseCategory,
  OperatingExpenseInput,
} from '../../lib/api/contracts'
import { formatShortDate } from '../../lib/format'
import { useAuthenticatedSession } from '../session/SessionContext'
import { CostForm } from './CostForm'
import { costToForm, emptyCostForm } from './costFormModel'
import { CostList } from './CostList'
import { CostsSummary } from './CostsSummary'
import { COST_CATEGORIES, COST_CATEGORY_LABELS } from './labels'
import {
  createOperatingExpense,
  deleteOperatingExpense,
  listOperatingExpenses,
  updateOperatingExpense,
} from './operatingExpensesApi'
import styles from '../../components/layout/RecordPage.module.css'

const MONTH_LENGTH = 7
const CATEGORY_CHIPS = COST_CATEGORIES.map((value) => ({
  value,
  label: COST_CATEGORY_LABELS[value],
}))

export function CostsPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const location = useLocation()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)

  const [month, setMonth] = useState(currentMonth)
  const [category, setCategory] = useState<OperatingExpenseCategory | null>(null)
  const [editing, setEditing] = useState<OperatingExpense | null>(null)
  const [pendingDelete, setPendingDelete] = useState<OperatingExpense | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [refreshToken, setRefreshToken] = useState(0)
  const [formKey, setFormKey] = useState(0)
  const formCardRef = useRef<HTMLDivElement>(null)

  const fetchPage = useCallback(
    (page: number, signal?: AbortSignal) =>
      listOperatingExpenses(activeProfile.id, month, category, page, signal),
    [activeProfile.id, month, category],
  )

  function afterChange(date: string) {
    setMonth(date.slice(0, MONTH_LENGTH))
    setRefreshToken((token) => token + 1)
    setFormKey((key) => key + 1)
  }

  async function handleCreate(input: OperatingExpenseInput) {
    await createOperatingExpense(activeProfile.id, input)
    notify('Custo registrado!')
    afterChange(input.expense_date)
  }

  async function handleUpdate(input: OperatingExpenseInput) {
    if (editing === null) return
    await updateOperatingExpense(activeProfile.id, editing.id, input)
    notify('Custo atualizado!')
    setEditing(null)
    afterChange(input.expense_date)
  }

  function startEditing(expense: OperatingExpense) {
    setEditing(expense)
    setFormKey((key) => key + 1)
    formCardRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  }

  function cancelEditing() {
    setEditing(null)
    setFormKey((key) => key + 1)
  }

  async function confirmDelete() {
    if (pendingDelete === null) return
    setDeleting(true)
    try {
      await deleteOperatingExpense(activeProfile.id, pendingDelete.id)
      if (editing?.id === pendingDelete.id) cancelEditing()
      notify('Custo excluído.')
      setRefreshToken((token) => token + 1)
      setPendingDelete(null)
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível excluir.', 'error')
    } finally {
      setDeleting(false)
    }
  }

  return (
    <>
      <PageHeader
        title="Custos operacionais"
        subtitle="Combustível, lavagem, pedágio e outros custos do trabalho"
      />

      <div className={styles.layout}>
        <div ref={formCardRef} id="registrar" className={styles.formColumn}>
          <Card title={editing ? 'Editar custo' : 'Registrar custo'} titleId="cost-form-title">
            <CostForm
              key={`${activeProfile.id}-${formKey}`}
              initialValues={editing ? costToForm(editing) : emptyCostForm(tenant.today)}
              maxDate={tenant.today}
              submitLabel={editing ? 'Salvar alterações' : 'Registrar custo'}
              focusOnMount={editing !== null || location.hash === '#registrar'}
              onSubmit={editing ? handleUpdate : handleCreate}
              onCancel={editing ? cancelEditing : undefined}
            />
          </Card>
        </div>

        <div className={styles.historyColumn}>
          <CostsSummary profileId={activeProfile.id} month={month} refreshToken={refreshToken} />

          <Card
            title="Histórico do mês"
            titleId="cost-history-title"
            actions={<MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />}
            className={styles.historyCard}
          >
            <div className={styles.filters}>
              <FilterChips<OperatingExpenseCategory>
                label="Filtrar por categoria"
                options={CATEGORY_CHIPS}
                value={category}
                allLabel="Todas"
                onChange={setCategory}
              />
            </div>
            <PaginatedMonthList
              key={`${activeProfile.id}-${month}-${category ?? 'all'}`}
              fetchPage={fetchPage}
              refreshToken={refreshToken}
              loadingLabel="Carregando custos…"
              noun={{ singular: 'lançamento', plural: 'lançamentos' }}
              empty={
                <EmptyState
                  icon="costs"
                  title={category ? 'Nenhum custo nesta categoria' : 'Nenhum custo neste mês'}
                  description="Registre combustível, pedágios e demais gastos do trabalho."
                />
              }
              renderItems={(expenses) => (
                <CostList expenses={expenses} onEdit={startEditing} onDelete={setPendingDelete} />
              )}
            />
          </Card>
        </div>
      </div>

      <ConfirmDialog
        open={pendingDelete !== null}
        title="Excluir custo?"
        description={
          pendingDelete
            ? `O custo de ${formatShortDate(pendingDelete.expense_date)} deixará de aparecer nos seus indicadores.`
            : ''
        }
        confirmLabel="Excluir"
        busy={deleting}
        onConfirm={() => void confirmDelete()}
        onCancel={() => setPendingDelete(null)}
      />
    </>
  )
}
