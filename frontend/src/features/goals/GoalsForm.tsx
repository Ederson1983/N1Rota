import { useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import type { GoalTargets } from '../../lib/api/contracts'
import { capitalize, formatMonth } from '../../lib/format'
import { parseGoalsForm, type GoalsFormErrors, type GoalsFormValues } from './goalsFormModel'
import styles from '../../components/forms/SectionedForm.module.css'

interface GoalsFormProps {
  initialValues: GoalsFormValues
  month: string
  onSubmit(targets: GoalTargets): Promise<void>
  onCancel?: () => void
}

type MoneyField = Exclude<
  keyof GoalsFormValues,
  'monthly_distance_km' | 'monthly_rides' | 'monthly_hours'
>

const MONEY_FIELDS: Array<{ field: MoneyField; label: string; hint?: string }> = [
  { field: 'monthly_received', label: 'Recebido no mês', hint: 'Valor líquido que cai na conta.' },
  {
    field: 'monthly_gross_revenue',
    label: 'Faturamento bruto no mês',
    hint: 'Antes da taxa da plataforma.',
  },
  {
    field: 'monthly_operating_result',
    label: 'Resultado após custos',
    hint: 'Recebido menos custos operacionais.',
  },
  { field: 'weekly_received', label: 'Recebido na semana' },
  { field: 'daily_received', label: 'Recebido por dia' },
  { field: 'monthly_savings', label: 'Economia no mês' },
]

/** Metas do Rota Livre: bruto, líquido, semanal, diária, km, corridas, horas e economia. */
export function GoalsForm({ initialValues, month, onSubmit, onCancel }: GoalsFormProps) {
  const [values, setValues] = useState(initialValues)
  const [errors, setErrors] = useState<GoalsFormErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)

  function update(field: keyof GoalsFormValues, value: string) {
    setValues((current) => ({ ...current, [field]: value }))
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setFormError(null)

    const parsed = parseGoalsForm(values)
    if (!parsed.ok) {
      setErrors(parsed.errors)
      return
    }

    setErrors({})
    setSubmitting(true)
    try {
      await onSubmit(parsed.targets)
    } catch (caught) {
      setFormError(caught instanceof ApiError ? caught.message : ApiError.network().message)
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <form className={styles.form} onSubmit={handleSubmit} noValidate aria-label="Definir metas">
      {formError && <Alert tone="danger">{formError}</Alert>}

      <fieldset className={styles.group}>
        <legend className={styles.legend}>Metas em dinheiro (R$)</legend>
        <div className={styles.grid}>
          {MONEY_FIELDS.map(({ field, label, hint }) => (
            <TextField
              key={field}
              label={label}
              prefix="R$"
              inputMode="decimal"
              placeholder="—"
              hint={hint}
              value={values[field]}
              onChange={(event) => update(field, event.target.value)}
              error={errors[field]}
            />
          ))}
        </div>
      </fieldset>

      <fieldset className={styles.group}>
        <legend className={styles.legend}>Metas de trabalho no mês</legend>
        <div className={styles.grid}>
          <TextField
            label="Km rodados"
            inputMode="decimal"
            placeholder="—"
            value={values.monthly_distance_km}
            onChange={(event) => update('monthly_distance_km', event.target.value)}
            error={errors.monthly_distance_km}
          />
          <TextField
            label="Corridas"
            inputMode="numeric"
            placeholder="—"
            value={values.monthly_rides}
            onChange={(event) => update('monthly_rides', event.target.value)}
            error={errors.monthly_rides}
          />
          <TextField
            label="Horas trabalhadas"
            inputMode="decimal"
            placeholder="—"
            value={values.monthly_hours}
            onChange={(event) => update('monthly_hours', event.target.value)}
            error={errors.monthly_hours}
          />
        </div>
      </fieldset>

      <p className={styles.validity}>
        Deixe em branco as metas que não quiser acompanhar. Valem a partir de{' '}
        <strong>{capitalize(formatMonth(month))}</strong> até você alterar novamente.
      </p>

      <div className={styles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          Salvar metas
        </Button>
      </div>
    </form>
  )
}
