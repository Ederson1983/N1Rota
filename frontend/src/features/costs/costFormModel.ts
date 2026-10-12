import type {
  OperatingExpense,
  OperatingExpenseCategory,
  OperatingExpenseInput,
} from '../../lib/api/contracts'
import { parseDecimalInput, toDecimalInput } from '../../lib/decimalInput'

const MONEY_FRACTION_DIGITS = 2
const LITERS_FRACTION_DIGITS = 3

export const COST_FIELDS = [
  'expense_date',
  'category',
  'description',
  'amount',
  'fuel_liters',
] as const satisfies readonly (keyof OperatingExpenseInput)[]

export interface CostFormValues {
  expenseDate: string
  category: OperatingExpenseCategory
  description: string
  amount: string
  fuelLiters: string
}

export type CostFormErrors = Partial<Record<keyof OperatingExpenseInput, string>>

export function emptyCostForm(today: string): CostFormValues {
  return { expenseDate: today, category: 'fuel', description: '', amount: '', fuelLiters: '' }
}

export function costToForm(expense: OperatingExpense): CostFormValues {
  return {
    expenseDate: expense.expense_date,
    category: expense.category,
    description: expense.description ?? '',
    amount: toDecimalInput(expense.amount),
    fuelLiters: toDecimalInput(expense.fuel_liters),
  }
}

type ParseResult =
  { ok: true; input: OperatingExpenseInput } | { ok: false; errors: CostFormErrors }

/** Normaliza o formulário para o contrato da API (regras ficam no backend). */
export function parseCostForm(values: CostFormValues): ParseResult {
  const errors: CostFormErrors = {}
  const isFuel = values.category === 'fuel'

  const amount = parseDecimalInput(values.amount, MONEY_FRACTION_DIGITS)
  if (amount === null) {
    errors.amount = 'Informe o valor, por exemplo 89,90.'
  }

  let liters: string | null = null
  if (isFuel && values.fuelLiters.trim() !== '') {
    liters = parseDecimalInput(values.fuelLiters, LITERS_FRACTION_DIGITS)
    if (liters === null) errors.fuel_liters = 'Quantidade de litros inválida.'
  }

  if (amount === null || Object.keys(errors).length > 0) {
    return { ok: false, errors }
  }

  const description = values.description.trim()

  return {
    ok: true,
    input: {
      expense_date: values.expenseDate,
      category: values.category,
      description: description === '' ? null : description,
      amount,
      // Litros só existem para combustível (regra do Rota Livre e do banco).
      fuel_liters: isFuel ? liters : null,
    },
  }
}
