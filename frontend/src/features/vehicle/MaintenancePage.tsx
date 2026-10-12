import { useCallback, useState, type FormEvent } from 'react'
import listStyles from '../../components/data/RecordList.module.css'
import formStyles from '../../components/forms/SectionedForm.module.css'
import { PageHeader } from '../../components/layout/PageHeader'
import layout from '../../components/layout/RecordPage.module.css'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { ConfirmDialog } from '../../components/ui/ConfirmDialog'
import { SelectField, TextField } from '../../components/ui/Field'
import { StatusBadge } from '../../components/ui/StatusBadge'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type {
  MaintenanceInput,
  MaintenanceOverview,
  MaintenanceRecord,
  MaintenanceType,
} from '../../lib/api/contracts'
import { toDecimalInput } from '../../lib/decimalInput'
import { formatCurrency, formatShortDate } from '../../lib/format'
import { optionalDecimal, requiredDecimal } from '../../lib/formValues'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useFormSubmit, type FieldErrors } from '../../lib/hooks/useFormSubmit'
import { MAINTENANCE_LABELS, MAINTENANCE_TYPES } from '../catalogLabels'
import { useAuthenticatedSession } from '../session/SessionContext'
import { deleteMaintenance, fetchMaintenance, saveMaintenance } from './vehicleApi'

const KM_FORMATTER = new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 0 })
const km = (value: string | null) =>
  value === null ? '—' : `${KM_FORMATTER.format(Number(value))} km`

/** Manutenção (M09): histórico de serviços e alertas de próximas revisões. */
export function MaintenancePage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const [refreshToken, setRefreshToken] = useState(0)
  const [editing, setEditing] = useState<MaintenanceRecord | null>(null)
  const [formKey, setFormKey] = useState(0)
  const [pendingDelete, setPendingDelete] = useState<MaintenanceRecord | null>(null)
  const loader = useCallback(
    (signal: AbortSignal) => fetchMaintenance(activeProfile.id, signal),
    [activeProfile.id],
  )
  const resource = useApiResource(loader, refreshToken)
  const refresh = () => setRefreshToken((token) => token + 1)
  const resetForm = () => {
    setEditing(null)
    setFormKey((key) => key + 1)
  }

  async function confirmDelete() {
    if (pendingDelete === null) return
    try {
      await deleteMaintenance(activeProfile.id, pendingDelete.id)
      notify('Manutenção excluída.')
      setPendingDelete(null)
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível excluir.', 'error')
    }
  }

  return (
    <>
      <PageHeader title="Manutenção" subtitle="Histórico de serviços e próximas revisões" />
      <div className={layout.layout}>
        <div className={layout.formColumn}>
          <Card
            title={editing ? 'Editar manutenção' : 'Registrar manutenção'}
            titleId="maintenance-form-title"
          >
            <MaintenanceForm
              key={`${formKey}-${editing?.id ?? 'new'}`}
              today={tenant.today}
              editing={editing}
              onCancel={editing ? resetForm : undefined}
              onSave={async (input) => {
                await saveMaintenance(activeProfile.id, input, editing?.id)
                notify(editing ? 'Manutenção atualizada!' : 'Manutenção registrada!')
                resetForm()
                refresh()
              }}
            />
          </Card>
        </div>
        <div className={layout.historyColumn}>
          {resource.isLoading ? (
            <LoadingState label="Carregando manutenções…" />
          ) : resource.error || resource.data === null ? (
            <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
          ) : (
            <>
              <Alerts overview={resource.data} />
              <Card
                title={`Histórico · total ${formatCurrency(resource.data.total_cost)}`}
                titleId="maintenance-history-title"
              >
                {resource.data.records.length === 0 ? (
                  <EmptyState
                    icon="maintenance"
                    title="Nenhuma manutenção registrada"
                    description="Registre revisões, trocas de óleo e reparos para receber alertas."
                  />
                ) : (
                  <ul className={listStyles.list}>
                    {resource.data.records.map((record) => (
                      <li key={record.id} className={listStyles.item}>
                        <div className={listStyles.main}>
                          <div>
                            <p className={listStyles.date}>
                              {MAINTENANCE_LABELS[record.service_type]}
                            </p>
                            <p className={listStyles.meta}>
                              {formatShortDate(record.service_date)} · {km(record.odometer_km)}
                              {record.workshop && ` · ${record.workshop}`}
                            </p>
                            {record.next_service_km && (
                              <p className={listStyles.meta}>
                                Próxima: {km(record.next_service_km)}
                              </p>
                            )}
                          </div>
                          <p className={`${listStyles.total} ${listStyles.totalNegative} tabular`}>
                            {formatCurrency(record.cost)}
                          </p>
                        </div>
                        <div className={listStyles.actions}>
                          <Button
                            variant="subtle"
                            icon="edit"
                            onClick={() => {
                              setEditing(record)
                              setFormKey((key) => key + 1)
                            }}
                          >
                            Editar
                            <span className="visually-hidden">
                              {' '}
                              {MAINTENANCE_LABELS[record.service_type]}
                            </span>
                          </Button>
                          <Button
                            variant="subtle"
                            icon="trash"
                            onClick={() => setPendingDelete(record)}
                          >
                            Excluir
                            <span className="visually-hidden">
                              {' '}
                              {MAINTENANCE_LABELS[record.service_type]}
                            </span>
                          </Button>
                        </div>
                      </li>
                    ))}
                  </ul>
                )}
              </Card>
            </>
          )}
        </div>
      </div>
      <ConfirmDialog
        open={pendingDelete !== null}
        title="Excluir manutenção?"
        description="O registro deixa de aparecer no histórico, nos alertas e nos custos do mês."
        confirmLabel="Excluir"
        onConfirm={() => void confirmDelete()}
        onCancel={() => setPendingDelete(null)}
      />
    </>
  )
}

function Alerts({ overview }: { overview: MaintenanceOverview }) {
  if (overview.reference_odometer_km === null) {
    return (
      <Alert tone="info">
        Informe o km atual no cadastro do veículo ou nas manutenções para receber alertas de
        revisão.
      </Alert>
    )
  }

  if (overview.alerts.length === 0) {
    return (
      <Alert tone="success">
        Nenhuma revisão próxima. Km de referência: {km(overview.reference_odometer_km)}.
      </Alert>
    )
  }

  return (
    <Card title="Alertas de revisão" titleId="maintenance-alerts-title">
      <ul className={listStyles.list}>
        {overview.alerts.map((alert) => (
          <li key={alert.service_type} className={listStyles.item}>
            <div className={listStyles.main}>
              <p className={listStyles.date}>{MAINTENANCE_LABELS[alert.service_type]}</p>
              <StatusBadge
                status={alert.status === 'overdue' ? 'overdue' : 'soon'}
                label={alert.status === 'overdue' ? 'Atrasada' : 'Em breve'}
              />
            </div>
            <p className={listStyles.meta}>
              Programada para {km(alert.next_service_km)} ·{' '}
              {Number(alert.remaining_km) > 0
                ? `faltam ${km(alert.remaining_km)}`
                : `passou ${km(String(-Number(alert.remaining_km)))}`}
            </p>
          </li>
        ))}
      </ul>
    </Card>
  )
}

const FIELDS = [
  'service_date',
  'service_type',
  'description',
  'odometer_km',
  'cost',
  'next_service_km',
  'workshop',
] as const
const TYPE_OPTIONS = MAINTENANCE_TYPES.map((value) => ({ value, label: MAINTENANCE_LABELS[value] }))

function MaintenanceForm({
  today,
  editing,
  onSave,
  onCancel,
}: {
  today: string
  editing: MaintenanceRecord | null
  onSave(input: MaintenanceInput): Promise<void>
  onCancel?: () => void
}) {
  const [date, setDate] = useState(editing?.service_date ?? today)
  const [type, setType] = useState<MaintenanceType>(editing?.service_type ?? 'general_review')
  const [odometer, setOdometer] = useState(toDecimalInput(editing?.odometer_km))
  const [cost, setCost] = useState(toDecimalInput(editing?.cost))
  const [next, setNext] = useState(toDecimalInput(editing?.next_service_km))
  const [workshop, setWorkshop] = useState(editing?.workshop ?? '')
  const [description, setDescription] = useState(editing?.description ?? '')
  const { errors, formError, submitting, submit } = useFormSubmit(FIELDS)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<(typeof FIELDS)[number]> = {}
    const costValue = requiredDecimal(cost)
    const odometerValue = optionalDecimal(odometer, 1)
    const nextValue = optionalDecimal(next, 1)
    if (costValue === undefined) local.cost = 'Informe o custo.'
    if (odometerValue === undefined) local.odometer_km = 'Km inválido.'
    if (nextValue === undefined) local.next_service_km = 'Km inválido.'

    await submit(local, () =>
      onSave({
        service_date: date,
        service_type: type,
        description: description.trim() || null,
        odometer_km: odometerValue ?? null,
        cost: costValue ?? '0',
        next_service_km: nextValue ?? null,
        workshop: workshop.trim() || null,
      }),
    )
  }

  return (
    <form className={formStyles.form} onSubmit={handleSubmit} noValidate aria-label="Manutenção">
      {formError && <Alert tone="danger">{formError}</Alert>}
      <div className={formStyles.grid}>
        <TextField
          label="Data"
          type="date"
          max={today}
          value={date}
          onChange={(event) => setDate(event.target.value)}
          error={errors.service_date}
        />
        <SelectField<MaintenanceType>
          label="Tipo"
          options={TYPE_OPTIONS}
          value={type}
          onChange={setType}
          error={errors.service_type}
        />
        <TextField
          label="Km atual"
          inputMode="decimal"
          placeholder="50000"
          value={odometer}
          onChange={(event) => setOdometer(event.target.value)}
          error={errors.odometer_km}
        />
        <TextField
          label="Custo"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          value={cost}
          onChange={(event) => setCost(event.target.value)}
          error={errors.cost}
        />
        <TextField
          label="Próxima revisão (km)"
          inputMode="decimal"
          placeholder="55000"
          value={next}
          onChange={(event) => setNext(event.target.value)}
          error={errors.next_service_km}
        />
        <TextField
          label="Oficina"
          value={workshop}
          onChange={(event) => setWorkshop(event.target.value)}
          error={errors.workshop}
        />
      </div>
      <TextField
        label="Descrição do serviço"
        value={description}
        onChange={(event) => setDescription(event.target.value)}
        error={errors.description}
      />
      <div className={formStyles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          {editing ? 'Salvar alterações' : 'Registrar manutenção'}
        </Button>
      </div>
    </form>
  )
}
