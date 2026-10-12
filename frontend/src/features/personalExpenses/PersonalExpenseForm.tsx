import { useState, type FormEvent } from 'react'
import formStyles from '../../components/forms/SectionedForm.module.css'
import { Alert } from '../../components/ui/Alert'
import { Button } from '../../components/ui/Button'
import { Checkbox } from '../../components/ui/Checkbox'
import { SelectField, TextField } from '../../components/ui/Field'
import type {
  PersonalExpense,
  PersonalExpenseCategory,
  PersonalExpenseInput,
} from '../../lib/api/contracts'
import { toDecimalInput } from '../../lib/decimalInput'
import { optionalInteger, requiredDecimal } from '../../lib/formValues'
import { useFormSubmit, type FieldErrors } from '../../lib/hooks/useFormSubmit'
import { PERSONAL_CATEGORIES, PERSONAL_CATEGORY_LABELS } from '../catalogLabels'

const FIELDS = [
  'category',
  'subcategory',
  'description',
  'amount',
  'expense_type',
  'is_recurring',
  'due_day',
  'start_month',
  'end_month',
] as const

const CATEGORY_OPTIONS = PERSONAL_CATEGORIES.map((value) => ({
  value,
  label: PERSONAL_CATEGORY_LABELS[value],
}))
const TYPE_OPTIONS = [
  { value: 'fixed' as const, label: 'Fixa (mesmo valor todo mês)' },
  { value: 'variable' as const, label: 'Variável (valor estimado)' },
]

interface PersonalExpenseFormProps {
  catalog: Record<PersonalExpenseCategory, string[]>
  month: string
  editing: PersonalExpense | null
  onSubmit(input: PersonalExpenseInput): Promise<void>
  onCancel?: () => void
}

/** Cadastro de despesa pessoal: categoria/subcategoria, vencimento e recorrência. */
export function PersonalExpenseForm({
  catalog,
  month,
  editing,
  onSubmit,
  onCancel,
}: PersonalExpenseFormProps) {
  const [category, setCategory] = useState<PersonalExpenseCategory>(editing?.category ?? 'housing')
  const [subcategory, setSubcategory] = useState(
    editing?.subcategory ?? catalog[editing?.category ?? 'housing'][0],
  )
  const [description, setDescription] = useState(editing?.description ?? '')
  const [amount, setAmount] = useState(toDecimalInput(editing?.amount))
  const [expenseType, setExpenseType] = useState<'fixed' | 'variable'>(
    editing?.expense_type ?? 'fixed',
  )
  const [recurring, setRecurring] = useState(editing?.is_recurring ?? true)
  const [dueDay, setDueDay] = useState(editing ? String(editing.due_day) : '10')
  const [startMonth, setStartMonth] = useState(editing?.start_month ?? month)
  const [endMonth, setEndMonth] = useState(editing?.end_month ?? '')
  const { errors, formError, submitting, submit } = useFormSubmit(FIELDS)

  function changeCategory(next: PersonalExpenseCategory) {
    setCategory(next)
    setSubcategory(catalog[next][0])
  }

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const local: FieldErrors<(typeof FIELDS)[number]> = {}
    const parsedAmount = requiredDecimal(amount)
    const day = optionalInteger(dueDay)

    if (parsedAmount === undefined) local.amount = 'Informe o valor mensal, por exemplo 150,00.'
    if (day === undefined || day === null || day < 1 || day > 31)
      local.due_day = 'Dia entre 1 e 31.'

    await submit(local, () =>
      onSubmit({
        category,
        subcategory,
        description: description.trim() || null,
        amount: parsedAmount ?? '0',
        expense_type: expenseType,
        is_recurring: recurring,
        due_day: day ?? 1,
        start_month: startMonth,
        end_month: recurring && endMonth ? endMonth : null,
      }),
    )
  }

  return (
    <form
      className={formStyles.form}
      onSubmit={handleSubmit}
      noValidate
      aria-label="Despesa pessoal"
    >
      {formError && <Alert tone="danger">{formError}</Alert>}
      <div className={formStyles.grid}>
        <SelectField
          label="Categoria"
          options={CATEGORY_OPTIONS}
          value={category}
          onChange={changeCategory}
          error={errors.category}
        />
        <SelectField
          label="Subcategoria"
          options={catalog[category].map((value) => ({ value, label: value }))}
          value={subcategory}
          onChange={setSubcategory}
          error={errors.subcategory}
        />
      </div>
      <TextField
        label="Descrição"
        placeholder="Opcional — ex.: Tim Controle, Condomínio Ed. Sol"
        maxLength={255}
        value={description}
        onChange={(event) => setDescription(event.target.value)}
        error={errors.description}
      />
      <div className={formStyles.grid}>
        <TextField
          label="Valor mensal"
          prefix="R$"
          inputMode="decimal"
          placeholder="0,00"
          value={amount}
          onChange={(event) => setAmount(event.target.value)}
          error={errors.amount}
        />
        <TextField
          label="Dia do vencimento"
          inputMode="numeric"
          value={dueDay}
          onChange={(event) => setDueDay(event.target.value)}
          error={errors.due_day}
        />
        <SelectField<'fixed' | 'variable'>
          label="Tipo"
          options={TYPE_OPTIONS}
          value={expenseType}
          onChange={setExpenseType}
          error={errors.expense_type}
        />
      </div>
      <Checkbox
        label="Despesa recorrente (todo mês)"
        description="Desmarque para uma despesa pontual, só no mês de início."
        checked={recurring}
        onChange={setRecurring}
      />
      <div className={formStyles.grid}>
        <TextField
          label={recurring ? 'A partir de' : 'Mês da despesa'}
          type="month"
          value={startMonth}
          onChange={(event) => setStartMonth(event.target.value)}
          error={errors.start_month}
        />
        {recurring && (
          <TextField
            label="Até (opcional)"
            type="month"
            hint="Em branco: sem data para acabar."
            value={endMonth}
            onChange={(event) => setEndMonth(event.target.value)}
            error={errors.end_month}
          />
        )}
      </div>
      <div className={formStyles.actions}>
        {onCancel && (
          <Button variant="ghost" onClick={onCancel} disabled={submitting}>
            Cancelar
          </Button>
        )}
        <Button type="submit" icon="check" loading={submitting}>
          {editing ? 'Salvar alterações' : 'Adicionar despesa'}
        </Button>
      </div>
    </form>
  )
}
