import { useState, type FormEvent } from 'react'
import formStyles from '../../components/forms/SectionedForm.module.css'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { TextField } from '../../components/ui/Field'
import type { Debt, DebtInput } from '../../lib/api/contracts'
import { optionalInteger, requiredDecimal } from '../../lib/formValues'
import { useFormSubmit, type FieldErrors } from '../../lib/hooks/useFormSubmit'

const FIELDS = [
  'description',
  'creditor',
  'total_amount',
  'installment_amount',
  'installments_count',
  'first_due_date',
] as const

interface DebtFormProps {
  today: string
  editing: Debt | null
  onCreate(input: DebtInput): Promise<void>
  onUpdate(input: Pick<DebtInput, 'description' | 'creditor'>): Promise<void>
  onCancel?: () => void
}

/**
 * Cadastro de dívida (gera as parcelas mensais). Na edição, apenas descrição
 * e credor: valores e parcelas não mudam depois de gerados.
 */
export function DebtForm({ today, editing, onCreate, onUpdate, onCancel }: DebtFormProps) {
  const [description, setDescription] = useState(editing?.description ?? '')
  const [creditor, setCreditor] = useState(editing?.creditor ?? '')
  const [total, setTotal] = useState('')
  const [installment, setInstallment] = useState('')
  const [count, setCount] = useState('')
  const [firstDue, setFirstDue] = useState(today)
  const { errors, formError, submitting, submit } = useFormSubmit(FIELDS)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<(typeof FIELDS)[number]> = {}
    if (description.trim().length < 2) local.description = 'Descreva a dívida.'

    if (editing) {
      await submit(local, () => onUpdate({ description, creditor: creditor.trim() || null }))
      return
    }

    const totalValue = requiredDecimal(total)
    const installmentValue = requiredDecimal(installment)
    const countValue = optionalInteger(count)
    if (totalValue === undefined) local.total_amount = 'Informe o total da dívida.'
    if (installmentValue === undefined) local.installment_amount = 'Informe o valor da parcela.'
    if (countValue === undefined || countValue === null || countValue < 1)
      local.installments_count = 'Informe o número de parcelas.'

    await submit(local, () =>
      onCreate({
        description,
        creditor: creditor.trim() || null,
        total_amount: totalValue ?? '0',
        installment_amount: installmentValue ?? '0',
        installments_count: countValue ?? 1,
        first_due_date: firstDue,
      }),
    )
  }

  return (
    <form className={formStyles.form} onSubmit={handleSubmit} noValidate aria-label="Dívida">
      {formError && <Alert tone="danger">{formError}</Alert>}
      <div className={formStyles.grid}>
        <TextField
          label="Descrição"
          placeholder="Ex.: Cartão de crédito"
          value={description}
          onChange={(event) => setDescription(event.target.value)}
          error={errors.description}
        />
        <TextField
          label="Credor"
          placeholder="Ex.: Banco"
          value={creditor}
          onChange={(event) => setCreditor(event.target.value)}
          error={errors.creditor}
        />
      </div>
      {editing ? (
        <p className={formStyles.validity}>
          Valores e parcelas não podem ser alterados. Para corrigi-los, exclua e cadastre a dívida
          de novo.
        </p>
      ) : (
        <div className={formStyles.grid}>
          <TextField
            label="Total da dívida"
            prefix="R$"
            inputMode="decimal"
            placeholder="0,00"
            value={total}
            onChange={(event) => setTotal(event.target.value)}
            error={errors.total_amount}
          />
          <TextField
            label="Valor da parcela"
            prefix="R$"
            inputMode="decimal"
            placeholder="0,00"
            value={installment}
            onChange={(event) => setInstallment(event.target.value)}
            error={errors.installment_amount}
          />
          <TextField
            label="Número de parcelas"
            inputMode="numeric"
            placeholder="12"
            value={count}
            onChange={(event) => setCount(event.target.value)}
            error={errors.installments_count}
          />
          <TextField
            label="1º vencimento"
            type="date"
            value={firstDue}
            onChange={(event) => setFirstDue(event.target.value)}
            error={errors.first_due_date}
          />
        </div>
      )}
      <div className={formStyles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          {editing ? 'Salvar alterações' : 'Adicionar dívida'}
        </Button>
      </div>
    </form>
  )
}
