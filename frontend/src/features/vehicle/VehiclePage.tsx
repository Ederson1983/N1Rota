import { useCallback, useState, type FormEvent } from 'react'
import formStyles from '../../components/forms/SectionedForm.module.css'
import { PageHeader } from '../../components/layout/PageHeader'
import layout from '../../components/layout/RecordPage.module.css'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Card } from '../../components/ui/Card'
import { TextField } from '../../components/ui/Field'
import { Kpi } from '../../components/ui/Kpi'
import { ErrorState, LoadingState } from '../../components/ui/StatusViews'
import { useToast } from '../../components/ui/toast/ToastContext'
import { ApiError } from '../../lib/api/ApiError'
import type { VehicleCostsBreakdown, VehicleInput, VehicleOverview } from '../../lib/api/contracts'
import { toDecimalInput } from '../../lib/decimalInput'
import { formatCurrency } from '../../lib/format'
import { optionalDecimal, optionalInteger, requiredDecimal } from '../../lib/formValues'
import { useApiResource } from '../../lib/hooks/useApiResource'
import { useFormSubmit, type FieldErrors } from '../../lib/hooks/useFormSubmit'
import { useAuthenticatedSession } from '../session/SessionContext'
import { fetchVehicle, saveVehicle } from './vehicleApi'
import styles from './VehiclePage.module.css'

const FIELDS = [
  'display_name',
  'model_year',
  'acquisition_value',
  'residual_value',
  'depreciation_km',
  'current_odometer_km',
  'monthly_km',
  'ipva_monthly',
  'insurance_monthly',
  'financing_monthly',
  'fuel_monthly',
] as const

type Field = (typeof FIELDS)[number]

const MONEY_FIELDS: Array<{ field: Field; label: string; hint?: string }> = [
  { field: 'acquisition_value', label: 'Valor de compra' },
  {
    field: 'residual_value',
    label: 'Valor residual estimado',
    hint: 'Quanto o carro vale ao fim da vida útil.',
  },
  { field: 'ipva_monthly', label: 'IPVA por mês' },
  {
    field: 'insurance_monthly',
    label: 'Seguro por mês',
    hint: 'Estimativa para a Meta do Dia (seguro anual ÷ 12). Os pagamentos ficam em Custos operacionais → Seguro do Veículo.',
  },
  {
    field: 'financing_monthly',
    label: 'Financiamento por mês',
    hint: 'Deixe em branco se já cadastrou em Dívidas & parcelas.',
  },
  { field: 'fuel_monthly', label: 'Combustível por mês' },
]

/** Veículo & depreciação (M10): custo real do carro próprio por mês, dia e km. */
export function VehiclePage() {
  const { activeProfile } = useAuthenticatedSession()
  const { notify } = useToast()
  const [refreshToken, setRefreshToken] = useState(0)
  const loader = useCallback(
    (signal: AbortSignal) => fetchVehicle(activeProfile.id, signal),
    [activeProfile.id],
  )
  const resource = useApiResource(loader, refreshToken)

  return (
    <>
      <PageHeader
        title="Veículo & depreciação"
        subtitle="Calcule o custo real do seu carro por mês"
      />
      {resource.isLoading ? (
        <LoadingState label="Carregando veículo…" />
      ) : resource.error || resource.data === null ? (
        <ErrorState error={resource.error ?? ApiError.network()} onRetry={resource.reload} />
      ) : (
        <div className={layout.layout}>
          <div className={layout.formColumn}>
            <Card title="Dados do veículo" titleId="vehicle-form-title">
              <VehicleForm
                key={JSON.stringify(resource.data.vehicle)}
                overview={resource.data}
                onSave={async (input) => {
                  await saveVehicle(activeProfile.id, input)
                  notify('Veículo salvo!')
                  setRefreshToken((token) => token + 1)
                }}
              />
            </Card>
          </div>
          <div className={layout.historyColumn}>
            {resource.data.costs ? (
              <Costs costs={resource.data.costs} />
            ) : (
              <Alert tone="info">
                Cadastre o veículo para calcular depreciação e custo por km. O custo mensal
                substitui a estimativa da Meta do Dia.
              </Alert>
            )}
          </div>
        </div>
      )}
    </>
  )
}

function Costs({ costs }: { costs: VehicleCostsBreakdown }) {
  return (
    <>
      <section className={styles.total} aria-labelledby="vehicle-total-title">
        <h2 id="vehicle-total-title" className={styles.totalLabel}>
          Custo total do veículo por mês
        </h2>
        <p className={`${styles.totalValue} tabular`}>{formatCurrency(costs.total)}</p>
        <p className={styles.totalDetail}>
          {formatCurrency(costs.per_day)}/dia ·{' '}
          {costs.per_km
            ? `${formatCurrency(costs.per_km)}/km`
            : 'informe km/mês para o custo por km'}
        </p>
      </section>
      <div className={styles.kpis}>
        <Kpi
          label="Depreciação/mês"
          value={formatCurrency(costs.depreciation)}
          tone="red"
          detail="(compra − residual) ÷ vida útil × km/mês"
        />
        <Kpi
          label="Custos fixos/mês"
          value={formatCurrency(costs.fixed)}
          tone="amber"
          detail="IPVA + seguro + financiamento"
        />
        <Kpi label="Combustível/mês" value={formatCurrency(costs.fuel)} tone="amber" />
      </div>
    </>
  )
}

function VehicleForm({
  overview,
  onSave,
}: {
  overview: VehicleOverview
  onSave(input: VehicleInput): Promise<void>
}) {
  const vehicle = overview.vehicle
  const [values, setValues] = useState<Record<Field, string>>({
    display_name: vehicle?.display_name ?? '',
    model_year: vehicle?.model_year ? String(vehicle.model_year) : '',
    acquisition_value: toDecimalInput(vehicle?.acquisition_value),
    residual_value: toDecimalInput(vehicle?.residual_value),
    depreciation_km: String(vehicle?.depreciation_km ?? overview.default_depreciation_km),
    current_odometer_km: toDecimalInput(vehicle?.current_odometer_km),
    monthly_km: toDecimalInput(vehicle?.monthly_km),
    ipva_monthly: toDecimalInput(vehicle?.ipva_monthly),
    insurance_monthly: toDecimalInput(vehicle?.insurance_monthly),
    financing_monthly: toDecimalInput(vehicle?.financing_monthly),
    fuel_monthly: toDecimalInput(vehicle?.fuel_monthly),
  })
  const { errors, formError, submitting, submit } = useFormSubmit(FIELDS)
  const set = (field: Field) => (event: { target: { value: string } }) =>
    setValues({ ...values, [field]: event.target.value })

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<Field> = {}
    const money = (field: Field, required = false) => {
      const parsed = required ? requiredDecimal(values[field]) : optionalDecimal(values[field])
      if (parsed === undefined) local[field] = 'Valor inválido.'
      return parsed ?? null
    }
    const km = (field: Field) => {
      const parsed = optionalDecimal(values[field], 1)
      if (parsed === undefined) local[field] = 'Quilometragem inválida.'
      return parsed ?? null
    }
    const year = optionalInteger(values.model_year)
    const lifespan = optionalInteger(values.depreciation_km)
    if (values.display_name.trim().length < 2) local.display_name = 'Informe o modelo.'
    if (year === undefined) local.model_year = 'Ano inválido.'
    if (lifespan === undefined || lifespan === null)
      local.depreciation_km = 'Informe a vida útil em km.'

    const input: VehicleInput = {
      display_name: values.display_name,
      model_year: year ?? null,
      acquisition_value: money('acquisition_value', true) ?? '0',
      residual_value: money('residual_value', true) ?? '0',
      depreciation_km: lifespan ?? overview.default_depreciation_km,
      current_odometer_km: km('current_odometer_km'),
      monthly_km: km('monthly_km'),
      ipva_monthly: money('ipva_monthly'),
      insurance_monthly: money('insurance_monthly'),
      financing_monthly: money('financing_monthly'),
      fuel_monthly: money('fuel_monthly'),
    }

    await submit(local, () => onSave(input))
  }

  return (
    <form
      className={formStyles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Dados do veículo"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      <div className={formStyles.grid}>
        <TextField
          label="Modelo / nome"
          placeholder="Ex.: HB20 2022"
          value={values.display_name}
          onChange={set('display_name')}
          error={errors.display_name}
        />
        <TextField
          label="Ano"
          inputMode="numeric"
          placeholder="2022"
          value={values.model_year}
          onChange={set('model_year')}
          error={errors.model_year}
        />
        <TextField
          label="Km atual"
          inputMode="decimal"
          placeholder="50000"
          value={values.current_odometer_km}
          onChange={set('current_odometer_km')}
          error={errors.current_odometer_km}
        />
        <TextField
          label="Km rodados por mês"
          inputMode="decimal"
          placeholder="3000"
          value={values.monthly_km}
          onChange={set('monthly_km')}
          error={errors.monthly_km}
        />
        <TextField
          label="Vida útil (km)"
          inputMode="numeric"
          hint="Sugestão inicial: 100.000 km. Ajuste conforme o uso do veículo."
          value={values.depreciation_km}
          onChange={set('depreciation_km')}
          error={errors.depreciation_km}
        />
      </div>
      <fieldset className={formStyles.group}>
        <legend className={formStyles.legend}>Valores</legend>
        <div className={formStyles.grid}>
          {MONEY_FIELDS.map(({ field, label, hint }) => (
            <TextField
              key={field}
              label={label}
              prefix="R$"
              inputMode="decimal"
              placeholder="0,00"
              hint={hint}
              value={values[field]}
              onChange={set(field)}
              error={errors[field]}
            />
          ))}
        </div>
      </fieldset>
      <div className={formStyles.actions}>
        <Button type="submit" icon="check" loading={submitting}>
          Salvar veículo
        </Button>
      </div>
    </form>
  )
}
