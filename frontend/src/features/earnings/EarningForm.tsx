import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField, type SelectOption } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import type { AmountBasis, EarningInput, Platform, Shift } from '../../lib/api/contracts'
import {
  parseEarningForm,
  type EarningFormErrors,
  type EarningFormValues,
} from './earningFormModel'
import {
  AMOUNT_BASES,
  AMOUNT_BASIS_LABELS,
  PLATFORM_LABELS,
  PLATFORMS,
  SHIFT_LABELS,
  SHIFTS,
} from './labels'
import styles from './EarningForm.module.css'

const PLATFORM_OPTIONS: SelectOption<Platform>[] = PLATFORMS.map((value) => ({
  value,
  label: PLATFORM_LABELS[value],
}))
const SHIFT_OPTIONS: SelectOption<Shift>[] = SHIFTS.map((value) => ({
  value,
  label: SHIFT_LABELS[value],
}))
const BASIS_OPTIONS: SelectOption<AmountBasis>[] = AMOUNT_BASES.map((value) => ({
  value,
  label: AMOUNT_BASIS_LABELS[value],
}))

interface EarningFormProps {
  initialValues: EarningFormValues
  maxDate: string
  submitLabel: string
  /** Foca o campo de valor ao abrir (atalho "Registrar" ou edição). */
  focusOnMount?: boolean
  onSubmit(input: EarningInput): Promise<void>
  onCancel?: () => void
}

export function EarningForm({
  initialValues,
  maxDate,
  submitLabel,
  focusOnMount = false,
  onSubmit,
  onCancel,
}: EarningFormProps) {
  const [values, setValues] = useState(initialValues)
  const [errors, setErrors] = useState<EarningFormErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const amountRef = useRef<HTMLInputElement>(null)

  useEffect(() => {
    if (focusOnMount) amountRef.current?.focus()
  }, [focusOnMount])

  function update<K extends keyof EarningFormValues>(field: K, value: EarningFormValues[K]) {
    setValues((current) => ({ ...current, [field]: value }))
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setFormError(null)

    const parsed = parseEarningForm(values)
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
        setErrors(toFormErrors(apiError))
      } else {
        setFormError(apiError.message)
      }
    } finally {
      setSubmitting(false)
    }
  }

  return (
    <form className={styles.form} onSubmit={handleSubmit} noValidate aria-label={submitLabel}>
      {formError && <Alert tone="danger">{formError}</Alert>}

      <div className={styles.primary}>
        <TextField
          ref={amountRef}
          label="Valor recebido"
          prefix="R$"
          inputMode="decimal"
          autoComplete="off"
          placeholder="0,00"
          required
          value={values.amount}
          onChange={(event) => update('amount', event.target.value)}
          error={errors.amount}
          className={styles.amountInput}
        />
        <SelectField
          label="Plataforma"
          options={PLATFORM_OPTIONS}
          value={values.platform}
          onChange={(value) => update('platform', value)}
          error={errors.platform}
        />
      </div>

      <div className={styles.grid}>
        <TextField
          label="Data"
          type="date"
          max={maxDate}
          required
          value={values.workDate}
          onChange={(event) => update('workDate', event.target.value)}
          error={errors.work_date}
        />
        <SelectField
          label="Turno"
          options={SHIFT_OPTIONS}
          value={values.shift}
          onChange={(value) => update('shift', value)}
          error={errors.shift}
        />
        <SelectField
          label="Tipo de valor"
          options={BASIS_OPTIONS}
          value={values.amountBasis}
          onChange={(value) => update('amountBasis', value)}
          error={errors.amount_basis}
          hint="Líquido: o que caiu na conta. Bruto: antes da taxa."
        />
        <TextField
          label="Gorjetas"
          prefix="R$"
          inputMode="decimal"
          autoComplete="off"
          placeholder="0,00"
          value={values.tips}
          onChange={(event) => update('tips', event.target.value)}
          error={errors.tips}
        />
        <TextField
          label="Corridas"
          inputMode="numeric"
          autoComplete="off"
          placeholder="0"
          value={values.ridesCount}
          onChange={(event) => update('ridesCount', event.target.value)}
          error={errors.rides_count}
        />
        <TextField
          label="Km rodados"
          inputMode="decimal"
          autoComplete="off"
          placeholder="0"
          value={values.distanceKm}
          onChange={(event) => update('distanceKm', event.target.value)}
          error={errors.distance_km}
        />
      </div>

      <fieldset className={styles.duration}>
        <legend className={styles.durationLegend}>Tempo trabalhado</legend>
        <div className={styles.durationFields}>
          <TextField
            label="Horas"
            inputMode="numeric"
            autoComplete="off"
            placeholder="0"
            value={values.hours}
            onChange={(event) => update('hours', event.target.value)}
          />
          <TextField
            label="Minutos"
            inputMode="numeric"
            autoComplete="off"
            placeholder="0"
            value={values.minutes}
            onChange={(event) => update('minutes', event.target.value)}
          />
        </div>
        {errors.worked_minutes && (
          <p className={styles.durationError} role="alert">
            {errors.worked_minutes}
          </p>
        )}
      </fieldset>

      <div className={styles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          {submitLabel}
        </Button>
      </div>
    </form>
  )
}

function toFormErrors(error: ApiError): EarningFormErrors {
  const fields: (keyof EarningInput)[] = [
    'work_date',
    'platform',
    'shift',
    'amount',
    'amount_basis',
    'tips',
    'rides_count',
    'distance_km',
    'worked_minutes',
  ]

  return Object.fromEntries(
    fields.flatMap((field) => {
      const message = error.fieldError(field)
      return message ? [[field, message]] : []
    }),
  )
}
