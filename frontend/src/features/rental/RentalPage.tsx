import { useCallback, useState, type FormEvent } from 'react'
import listStyles from '../../components/data/RecordList.module.css'
import formStyles from '../../components/forms/SectionedForm.module.css'
import { PageHeader } from '../../components/layout/PageHeader'
import layout from '../../components/layout/RecordPage.module.css'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { TextField } from '../../components/ui/Field'
import { Kpi } from '../../components/ui/Kpi'
import { MonthNavigator } from '../../components/ui/MonthNavigator'
import { EmptyState, ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { RentalOverview } from '../../lib/api/contracts'
import { toDecimalInput } from '../../lib/decimalInput'
import { formatCurrency, formatShortDate } from '../../lib/format'
import { optionalDecimal, optionalInteger, requiredDecimal } from '../../lib/formValues'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useFormSubmit, type FieldErrors } from '../../lib/hooks/useFormSubmit'
import { useAuthenticatedSession } from '../session/SessionContext'
import {
  createRentalPayment,
  deleteRentalPayment,
  fetchRental,
  saveRentalSettings,
} from './rentalApi'
import styles from './RentalPage.module.css'

const MONTH_LENGTH = 7

/** Aluguel semanal (M08): custo diário = aluguel semanal ÷ dias trabalhados na semana. */
export function RentalPage() {
  const { tenant, activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const currentMonth = tenant.today.slice(0, MONTH_LENGTH)
  const [month, setMonth] = useState(currentMonth)
  const [refreshToken, setRefreshToken] = useState(0)

  const loader = useCallback(
    (signal: AbortSignal) => fetchRental(activeProfile.id, month, signal),
    [activeProfile.id, month],
  )
  const resource = useApiResource(loader, refreshToken)
  const refresh = () => setRefreshToken((token) => token + 1)

  async function removePayment(id: string) {
    try {
      await deleteRentalPayment(activeProfile.id, id)
      notify('Pagamento removido.')
      refresh()
    } catch (error) {
      notify(error instanceof ApiError ? error.message : 'Não foi possível remover.', 'error')
    }
  }

  return (
    <>
      <PageHeader
        title="Aluguel semanal"
        subtitle="Custo diário = aluguel semanal ÷ dias trabalhados na semana"
        actions={<MonthNavigator month={month} maxMonth={currentMonth} onChange={setMonth} />}
      />
      {resource.isLoading ? (
        <LoadingState label="Carregando aluguel…" />
      ) : resource.error || resource.data === null ? (
        <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
      ) : (
        <div className={layout.layout}>
          <div className={layout.formColumn}>
            <div className={styles.stack}>
              <Card title="Configuração do aluguel" titleId="rental-settings-title">
                <SettingsForm
                  key={`${month}-${JSON.stringify(resource.data.settings)}`}
                  overview={resource.data}
                  onSave={async (input) => {
                    await saveRentalSettings(activeProfile.id, { month, ...input })
                    notify('Configuração salva!')
                    refresh()
                  }}
                />
              </Card>
              <Card title="Registrar pagamento semanal" titleId="rental-payment-title">
                <PaymentForm
                  key={`${JSON.stringify(resource.data.settings)}-${resource.data.payments.length}`}
                  today={tenant.today}
                  suggestion={resource.data.settings}
                  onSave={async (input) => {
                    await createRentalPayment(activeProfile.id, input)
                    notify('Pagamento registrado!')
                    refresh()
                  }}
                />
              </Card>
            </div>
          </div>
          <div className={layout.historyColumn}>
            <Estimate overview={resource.data} />
            <Card title="Histórico de pagamentos" titleId="rental-history-title">
              {resource.data.payments.length === 0 ? (
                <EmptyState
                  icon="rental"
                  title="Nenhum pagamento registrado"
                  description="Registre cada pagamento semanal do aluguel."
                />
              ) : (
                <ul className={listStyles.list}>
                  {resource.data.payments.map((payment) => (
                    <li key={payment.id} className={listStyles.item}>
                      <div className={listStyles.main}>
                        <div>
                          <p className={listStyles.date}>
                            {formatShortDate(payment.period_start)} a{' '}
                            {formatShortDate(payment.period_end)}
                          </p>
                          <p className={listStyles.meta}>
                            {payment.workdays} dias trabalhados ·{' '}
                            {formatCurrency(payment.cost_per_workday)}/dia · pago em{' '}
                            {formatShortDate(payment.paid_at)}
                          </p>
                        </div>
                        <p className={`${listStyles.total} ${listStyles.totalNegative} tabular`}>
                          {formatCurrency(payment.amount)}
                        </p>
                      </div>
                      <div className={listStyles.actions}>
                        <Button
                          variant="subtle"
                          icon="trash"
                          onClick={() => void removePayment(payment.id)}
                        >
                          Remover
                          <span className="visually-hidden">
                            {' '}
                            pagamento de {formatShortDate(payment.period_start)}
                          </span>
                        </Button>
                      </div>
                    </li>
                  ))}
                </ul>
              )}
            </Card>
          </div>
        </div>
      )}
    </>
  )
}

function Estimate({ overview }: { overview: RentalOverview }) {
  if (overview.estimate === null) {
    return (
      <Alert tone="info">
        Configure o aluguel para calcular o custo mensal. Ele substitui a estimativa digitada na
        Régua do Dia.
      </Alert>
    )
  }

  return (
    <div className={styles.kpis}>
      <Kpi
        label="Custo por dia trabalhado"
        value={formatCurrency(overview.estimate.cost_per_workday)}
        tone="amber"
      />
      <Kpi
        label="Custo mensal estimado"
        value={formatCurrency(overview.estimate.total)}
        detail="usado pela Régua do Dia"
        tone="red"
      />
      <Kpi label="Aluguel/mês (×4,33)" value={formatCurrency(overview.estimate.rent_monthly)} />
      <Kpi label="Combustível/mês" value={formatCurrency(overview.estimate.fuel_monthly)} />
      <Kpi
        label="Pago neste mês"
        value={formatCurrency(overview.month_paid_total)}
        detail={`${overview.month_payments_count} pagamento(s)`}
        tone="green"
      />
      <Kpi label="Outros custos/mês" value={formatCurrency(overview.estimate.other_monthly)} />
    </div>
  )
}

const SETTINGS_FIELDS = [
  'weekly_amount',
  'workdays_per_week',
  'daily_fuel_estimate',
  'other_monthly_costs',
  'month',
] as const

interface SettingsInput {
  weekly_amount: string
  workdays_per_week: number
  daily_fuel_estimate: string | null
  other_monthly_costs: string | null
}

function SettingsForm({
  overview,
  onSave,
}: {
  overview: RentalOverview
  onSave(input: SettingsInput): Promise<void>
}) {
  const [weekly, setWeekly] = useState(toDecimalInput(overview.settings?.weekly_amount))
  const [days, setDays] = useState(
    overview.settings ? String(overview.settings.workdays_per_week) : '6',
  )
  const [fuel, setFuel] = useState(toDecimalInput(overview.settings?.daily_fuel_estimate))
  const [other, setOther] = useState(toDecimalInput(overview.settings?.other_monthly_costs))
  const { errors, formError, submitting, submit } = useFormSubmit(SETTINGS_FIELDS)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<(typeof SETTINGS_FIELDS)[number]> = {}
    const weeklyValue = requiredDecimal(weekly)
    const daysValue = optionalInteger(days)
    const fuelValue = optionalDecimal(fuel)
    const otherValue = optionalDecimal(other)
    if (weeklyValue === undefined) local.weekly_amount = 'Informe o valor semanal.'
    if (daysValue === undefined || daysValue === null || daysValue < 1 || daysValue > 7)
      local.workdays_per_week = 'Entre 1 e 7 dias.'
    if (fuelValue === undefined) local.daily_fuel_estimate = 'Valor inválido.'
    if (otherValue === undefined) local.other_monthly_costs = 'Valor inválido.'

    await submit(local, () =>
      onSave({
        weekly_amount: weeklyValue ?? '0',
        workdays_per_week: daysValue ?? 6,
        daily_fuel_estimate: fuelValue ?? null,
        other_monthly_costs: otherValue ?? null,
      }),
    )
  }

  return (
    <form
      className={formStyles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Configuração do aluguel"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      {errors.month && <Alert tone="danger">{errors.month}</Alert>}
      <div className={formStyles.grid}>
        <TextField
          label="Valor semanal"
          prefix="R$"
          inputMode="decimal"
          placeholder="900,00"
          value={weekly}
          onChange={(event) => setWeekly(event.target.value)}
          error={errors.weekly_amount}
        />
        <TextField
          label="Dias trabalhados/semana"
          inputMode="numeric"
          value={days}
          onChange={(event) => setDays(event.target.value)}
          error={errors.workdays_per_week}
        />
        <TextField
          label="Combustível por dia"
          prefix="R$"
          inputMode="decimal"
          placeholder="40,00"
          value={fuel}
          onChange={(event) => setFuel(event.target.value)}
          error={errors.daily_fuel_estimate}
        />
        <TextField
          label="Outros custos/mês"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          value={other}
          onChange={(event) => setOther(event.target.value)}
          error={errors.other_monthly_costs}
        />
      </div>
      <div className={formStyles.actions}>
        <Button type="submit" icon="check" loading={submitting}>
          Salvar configuração
        </Button>
      </div>
    </form>
  )
}

const PAYMENT_FIELDS = ['period_start', 'period_end', 'amount', 'workdays', 'paid_at'] as const

function PaymentForm({
  today,
  suggestion,
  onSave,
}: {
  today: string
  suggestion: RentalOverview['settings']
  onSave(input: {
    period_start: string
    amount: string
    workdays: number
    paid_at: string
  }): Promise<void>
}) {
  const [start, setStart] = useState(today)
  const [amount, setAmount] = useState(toDecimalInput(suggestion?.weekly_amount))
  const [days, setDays] = useState(suggestion ? String(suggestion.workdays_per_week) : '6')
  const [paidAt, setPaidAt] = useState(today)
  const { errors, formError, submitting, submit } = useFormSubmit(PAYMENT_FIELDS)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<(typeof PAYMENT_FIELDS)[number]> = {}
    const amountValue = requiredDecimal(amount)
    const daysValue = optionalInteger(days)
    if (amountValue === undefined) local.amount = 'Informe o valor pago.'
    if (daysValue === undefined || daysValue === null || daysValue < 1 || daysValue > 7)
      local.workdays = 'Entre 1 e 7 dias.'

    await submit(local, () =>
      onSave({
        period_start: start,
        amount: amountValue ?? '0',
        workdays: daysValue ?? 6,
        paid_at: paidAt,
      }),
    )
  }

  return (
    <form
      className={formStyles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Pagamento semanal"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      <div className={formStyles.grid}>
        <TextField
          label="Início da semana"
          type="date"
          hint="A semana vai até 6 dias depois."
          value={start}
          onChange={(event) => setStart(event.target.value)}
          error={errors.period_start ?? errors.period_end}
        />
        <TextField
          label="Valor pago"
          prefix="R$"
          inputMode="decimal"
          value={amount}
          onChange={(event) => setAmount(event.target.value)}
          error={errors.amount}
        />
        <TextField
          label="Dias trabalhados"
          inputMode="numeric"
          value={days}
          onChange={(event) => setDays(event.target.value)}
          error={errors.workdays}
        />
        <TextField
          label="Data do pagamento"
          type="date"
          max={today}
          value={paidAt}
          onChange={(event) => setPaidAt(event.target.value)}
          error={errors.paid_at}
        />
      </div>
      <div className={formStyles.actions}>
        <Button type="submit" icon="check" loading={submitting}>
          Registrar pagamento
        </Button>
      </div>
    </form>
  )
}
