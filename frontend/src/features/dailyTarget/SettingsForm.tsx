import { useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Checkbox } from '../../components/ui/Checkbox'
import { TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import type { FinancialSettingsInput, ProfileType } from '../../lib/api/contracts'
import { fieldErrors } from '../../lib/api/fieldErrors'
import { capitalize, formatMonth } from '../../lib/format'
import {
  parseSettingsForm,
  SETTINGS_FIELDS,
  type SettingsFormErrors,
  type SettingsFormValues,
} from './settingsFormModel'
import styles from '../../components/forms/SectionedForm.module.css'

const VEHICLE_COST_HINTS: Record<ProfileType, string> = {
  owner: 'Estimativa mensal: depreciação, IPVA, seguro, financiamento e combustível.',
  renter: 'Estimativa mensal: aluguel semanal × 4,33 + combustível previsto.',
}

interface SettingsFormProps {
  initialValues: SettingsFormValues
  month: string
  profileType: ProfileType
  onSubmit(input: FinancialSettingsInput): Promise<void>
  onCancel?: () => void
}

/** Parâmetros da Régua do Dia, gravados para a competência exibida. */
export function SettingsForm({
  initialValues,
  month,
  profileType,
  onSubmit,
  onCancel,
}: SettingsFormProps) {
  const [values, setValues] = useState(initialValues)
  const [errors, setErrors] = useState<SettingsFormErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)

  function update<K extends keyof SettingsFormValues>(field: K, value: SettingsFormValues[K]) {
    setValues((current) => ({ ...current, [field]: value }))
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setFormError(null)

    const parsed = parseSettingsForm(values, month)
    if (!parsed.ok) {
      setErrors(parsed.errors)
      return
    }

    setErrors({})
    setSubmitting(true)
    try {
      await onSubmit(parsed.input)
    } catch (caught) {
      const apiError = caught instanceof ApiError ? caught : ApiError.network()
      if (apiError.isValidation) {
        setErrors(fieldErrors(apiError, SETTINGS_FIELDS))
      } else {
        setFormError(apiError.message)
      }
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <form
      className={styles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Configurar Régua do Dia"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      {errors.month && <Alert tone="danger">{errors.month}</Alert>}

      <fieldset className={styles.group}>
        <legend className={styles.legend}>Quanto você precisa no mês</legend>
        <TextField
          label="Renda desejada"
          prefix="R$"
          inputMode="decimal"
          placeholder="3.000,00"
          hint="O que você quer que sobre para você no mês."
          value={values.desiredIncome}
          onChange={(event) => update('desiredIncome', event.target.value)}
          error={errors.desired_income}
        />
        <Checkbox
          label="Somar despesas pessoais fixas"
          description="Marque se a renda desejada é uma sobra além das contas da casa. Desmarque se ela já cobre essas contas."
          checked={values.includePersonalExpenses}
          onChange={(checked) => update('includePersonalExpenses', checked)}
        />
        {values.includePersonalExpenses && (
          <TextField
            label="Despesas pessoais fixas"
            prefix="R$"
            inputMode="decimal"
            placeholder="0,00"
            hint="Aluguel, contas, mercado… (total do mês)."
            value={values.personalExpenses}
            onChange={(event) => update('personalExpenses', event.target.value)}
            error={errors.personal_expenses_monthly}
          />
        )}
        <div className={styles.grid}>
          <TextField
            label="Parcelas de dívidas"
            prefix="R$"
            inputMode="decimal"
            placeholder="0,00"
            value={values.debtInstallments}
            onChange={(event) => update('debtInstallments', event.target.value)}
            error={errors.debt_installments_monthly}
          />
          <TextField
            label="Tributos (DAS MEI)"
            prefix="R$"
            inputMode="decimal"
            placeholder="75,90"
            value={values.taxes}
            onChange={(event) => update('taxes', event.target.value)}
            error={errors.taxes_monthly}
          />
        </div>
        <TextField
          label="Custos do veículo previstos"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          hint={VEHICLE_COST_HINTS[profileType]}
          value={values.operatingCosts}
          onChange={(event) => update('operatingCosts', event.target.value)}
          error={errors.operating_costs_monthly}
        />
      </fieldset>

      <fieldset className={styles.group}>
        <legend className={styles.legend}>Como você trabalha</legend>
        <div className={styles.grid}>
          <TextField
            label="Reserva de emergência (%)"
            inputMode="decimal"
            placeholder="10"
            hint="Percentual da renda desejada."
            value={values.reservePercentage}
            onChange={(event) => update('reservePercentage', event.target.value)}
            error={errors.reserve_percentage}
          />
          <TextField
            label="Taxa da plataforma (%)"
            inputMode="decimal"
            placeholder="22"
            hint="Converte ganhos brutos e mostra o bruto equivalente."
            value={values.platformRate}
            onChange={(event) => update('platformRate', event.target.value)}
            error={errors.platform_rate}
          />
          <TextField
            label="Dias de trabalho no mês"
            inputMode="numeric"
            placeholder="22"
            value={values.plannedWorkdays}
            onChange={(event) => update('plannedWorkdays', event.target.value)}
            error={errors.planned_workdays}
          />
        </div>
      </fieldset>

      <p className={styles.validity}>
        Vale a partir de <strong>{capitalize(formatMonth(month))}</strong> e nos meses seguintes,
        até você alterar novamente. Meses anteriores mantêm seus parâmetros.
      </p>

      <div className={styles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          Salvar e calcular
        </Button>
      </div>
    </form>
  )
}
