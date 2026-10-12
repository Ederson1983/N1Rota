import { useEffect, useRef, useState, type FormEvent } from 'react'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { SelectField, TextField, type SelectOption } from '../../components/ui/Field'
import { ApiError } from '../../lib/api/ApiError'
import type { OperatingExpenseCategory, OperatingExpenseInput } from '../../lib/api/contracts'
import { fieldErrors } from '../../lib/api/fieldErrors'
import {
  COST_FIELDS,
  parseCostForm,
  type CostFormErrors,
  type CostFormValues,
} from './costFormModel'
import { COST_CATEGORIES, COST_CATEGORY_LABELS } from './labels'
import styles from '../../components/forms/RecordForm.module.css'

const CATEGORY_OPTIONS: SelectOption<OperatingExpenseCategory>[] = COST_CATEGORIES.map((value) => ({
  value,
  label: COST_CATEGORY_LABELS[value],
}))

interface CostFormProps {
  initialValues: CostFormValues
  maxDate: string
  submitLabel: string
  focusOnMount?: boolean
  onSubmit(input: OperatingExpenseInput): Promise<void>
  onCancel?: () => void
}

/** Registro de custo operacional; "Litros" aparece só para combustível. */
export function CostForm({
  initialValues,
  maxDate,
  submitLabel,
  focusOnMount = false,
  onSubmit,
  onCancel,
}: CostFormProps) {
  const [values, setValues] = useState(initialValues)
  const [errors, setErrors] = useState<CostFormErrors>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)
  const amountRef = useRef<HTMLInputElement>(null)

  useEffect(() => {
    if (focusOnMount) amountRef.current?.focus()
  }, [focusOnMount])

  function update<K extends keyof CostFormValues>(field: K, value: CostFormValues[K]) {
    setValues((current) => ({ ...current, [field]: value }))
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    setFormError(null)

    const parsed = parseCostForm(values)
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
        setErrors(fieldErrors(apiError, COST_FIELDS))
      } else {
        setFormError(apiError.message)
      }
    } finally {
      setSubmitting(false)
    }
  }

  const isFuel = values.category === 'fuel'

  return (
    <form className={styles.form} onSubmit={handleSubmit} noValidate aria-label={submitLabel}>
      {formError && <Alert tone="danger">{formError}</Alert>}

      <div className={styles.primary}>
        <TextField
          ref={amountRef}
          label="Valor do custo"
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
          label="Categoria"
          options={CATEGORY_OPTIONS}
          value={values.category}
          onChange={(value) => update('category', value)}
          error={errors.category}
        />
      </div>

      <div className={styles.grid}>
        <TextField
          label="Data"
          type="date"
          max={maxDate}
          required
          value={values.expenseDate}
          onChange={(event) => update('expenseDate', event.target.value)}
          error={errors.expense_date}
        />
        {isFuel && (
          <TextField
            label="Litros"
            inputMode="decimal"
            autoComplete="off"
            placeholder="0"
            hint="Opcional"
            value={values.fuelLiters}
            onChange={(event) => update('fuelLiters', event.target.value)}
            error={errors.fuel_liters}
          />
        )}
      </div>

      <TextField
        label="Descrição"
        autoComplete="off"
        placeholder="Opcional — ex.: posto, praça de pedágio"
        maxLength={255}
        value={values.description}
        onChange={(event) => update('description', event.target.value)}
        error={errors.description}
      />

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
