import { useRef, useState } from 'react'
import { useLocation } from 'react-router'
import { PageHeader } from '../../components/layout/PageHeader'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { Earning, EarningInput } from '../../lib/api/contracts'
import { formatShortDate } from '../../lib/format'
import { useAuthenticatedSession } from '../session/SessionContext'
import { createEarning, deleteEarning, updateEarning } from './earningsApi'
import { EarningForm } from './EarningForm'
import { earningToForm, emptyEarningForm } from './earningFormModel'
import { MonthEarnings } from './MonthEarnings'
import styles from '../../components/layout/RecordPage.module.css'

const MONTH_LENGTH = 7

export function EarningsPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const location = useLocation()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)

  const [month, setMonth] = useState(currentMonth)
  const [editing, setEditing] = useState<Earning | null>(null)
  const [pendingDelete, setPendingDelete] = useState<Earning | null>(null)
  const [deleting, setDeleting] = useState(false)
  const [refreshToken, setRefreshToken] = useState(0)
  const [formKey, setFormKey] = useState(0)
  const formCardRef = useRef<HTMLDivElement>(null)

  function afterChange(workDate: string) {
    setMonth(workDate.slice(0, MONTH_LENGTH))
    setRefreshToken((token) => token + 1)
    setFormKey((key) => key + 1)
  }

  async function handleCreate(input: EarningInput) {
    await createEarning(activeProfile.id, input)
    notify('Ganho registrado!')
    afterChange(input.work_date)
  }

  async function handleUpdate(input: EarningInput) {
    if (editing === null) return
    await updateEarning(activeProfile.id, editing.id, input)
    notify('Ganho atualizado!')
    setEditing(null)
    afterChange(input.work_date)
  }

  function startEditing(earning: Earning) {
    setEditing(earning)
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
      await deleteEarning(activeProfile.id, pendingDelete.id)
      if (editing?.id === pendingDelete.id) cancelEditing()
      notify('Ganho excluído.')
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
      <PageHeader title="Ganhos" subtitle="Registre suas corridas e rendimentos" />

      <div className={styles.layout}>
        <div ref={formCardRef} id="registrar" className={styles.formColumn}>
          <Card title={editing ? 'Editar ganho' : 'Registrar ganho'} titleId="earning-form-title">
            <EarningForm
              key={`${activeProfile.id}-${formKey}`}
              initialValues={editing ? earningToForm(editing) : emptyEarningForm(tenant.today)}
              maxDate={tenant.today}
              submitLabel={editing ? 'Salvar alterações' : 'Registrar ganho'}
              focusOnMount={editing !== null || location.hash === '#registrar'}
              onSubmit={editing ? handleUpdate : handleCreate}
              onCancel={editing ? cancelEditing : undefined}
            />
          </Card>
        </div>

        <Card
          title="Histórico do mês"
          titleId="earning-history-title"
          actions={<MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />}
          className={styles.historyCard}
        >
          <MonthEarnings
            key={`${activeProfile.id}-${month}`}
            profileId={activeProfile.id}
            month={month}
            refreshToken={refreshToken}
            onEdit={startEditing}
            onDelete={setPendingDelete}
          />
        </Card>
      </div>

      <ConfirmDialog
        open={pendingDelete !== null}
        title="Excluir ganho?"
        description={
          pendingDelete
            ? `O lançamento de ${formatShortDate(pendingDelete.work_date)} deixará de aparecer nos seus indicadores.`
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
