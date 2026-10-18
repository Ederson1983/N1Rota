import type {
  InsurancePeriod,
  OperatingExpense,
  OperatingExpenseCategory,
  OperatingExpenseInput,
} from '../../lib/api/contracts'
import { parseDecimalInput, toDecimalInput } from '../../lib/decimalInput'

const MONEY_FRACTION_DIGITS = 2
const LITERS_FRACTION_DIGITS = 3
/** Parcelamento máximo do seguro anual (mesma regra do backend). */
export const MAX_INSURANCE_INSTALLMENTS = 12

export const COST_FIELDS = [
  'expense_date',
  'category',
  'description',
  'amount',
  'fuel_liters',
  'insurance_period',
  'installment_number',
  'installments_count',
] as const satisfies readonly (keyof OperatingExpenseInput)[]

export interface CostFormValues {
  expenseDate: string
  category: OperatingExpenseCategory
  description: string
  amount: string
  fuelLiters: string
  insurancePeriod: InsurancePeriod
  installmentNumber: string
  installmentsCount: string
}

export type CostFormErrors = Partial<Record<keyof OperatingExpenseInput, string>>

export function emptyCostForm(today: string): CostFormValues {
  return {
    expenseDate: today,
    category: 'fuel',
    description: '',
    amount: '',
    fuelLiters: '',
    insurancePeriod: 'monthly',
    installmentNumber: '',
    installmentsCount: '',
  }
}

export function costToForm(expense: OperatingExpense): CostFormValues {
  return {
    expenseDate: expense.expense_date,
    category: expense.category,
    description: expense.description ?? '',
    amount: toDecimalInput(expense.amount),
    fuelLiters: toDecimalInput(expense.fuel_liters),
    insurancePeriod: expense.insurance_period ?? 'monthly',
    installmentNumber: expense.installment_number?.toString() ?? '',
    installmentsCount: expense.installments_count?.toString() ?? '',
  }
}

type ParseResult =
  { ok: true; input: OperatingExpenseInput } | { ok: false; errors: CostFormErrors }

function parseCount(text: string): number | null {
  return /^\d{1,2}$/.test(text.trim()) ? Number(text.trim()) : null
}

/**
 * Equivalente mensal do seguro (referência gerencial, nunca somada como gasto):
 * anual à vista = valor ÷ 12; anual parcelado = valor da parcela × parcelas ÷ 12;
 * mensal = o próprio valor. Mesmo cálculo do backend; null se ainda incompleto.
 */
export function insuranceMonthlyPreview(values: CostFormValues): number | null {
  const amount = parseDecimalInput(values.amount, MONEY_FRACTION_DIGITS)
  if (amount === null) return null
  if (values.insurancePeriod === 'monthly') return Number(amount)
  const count = parseCount(values.installmentsCount)
  const cycleTotal = Number(amount) * (count ?? 1)
  return Math.round((cycleTotal / 12) * 100) / 100
}

/** Normaliza o formulário para o contrato da API (regras ficam no backend). */
export function parseCostForm(values: CostFormValues): ParseResult {
  const errors: CostFormErrors = {}
  const isFuel = values.category === 'fuel'
  const isInsurance = values.category === 'vehicle_insurance'

  const amount = parseDecimalInput(values.amount, MONEY_FRACTION_DIGITS)
  if (amount === null) {
    errors.amount = 'Informe o valor, por exemplo 89,90.'
  }

  let liters: string | null = null
  if (isFuel && values.fuelLiters.trim() !== '') {
    liters = parseDecimalInput(values.fuelLiters, LITERS_FRACTION_DIGITS)
    if (liters === null) errors.fuel_liters = 'Quantidade de litros inválida.'
  }

  // Parcela X de N: só no seguro anual; os dois campos juntos ou nenhum.
  let installmentNumber: number | null = null
  let installmentsCount: number | null = null
  const usesInstallments =
    isInsurance &&
    values.insurancePeriod === 'annual' &&
    (values.installmentNumber.trim() !== '' || values.installmentsCount.trim() !== '')
  if (usesInstallments) {
    installmentNumber = parseCount(values.installmentNumber)
    installmentsCount = parseCount(values.installmentsCount)
    if (
      installmentsCount === null ||
      installmentsCount < 2 ||
      installmentsCount > MAX_INSURANCE_INSTALLMENTS
    ) {
      errors.installments_count = `Informe o total de parcelas (2 a ${MAX_INSURANCE_INSTALLMENTS}).`
    }
    if (
      installmentNumber === null ||
      installmentNumber < 1 ||
      (installmentsCount !== null && installmentNumber > installmentsCount)
    ) {
      errors.installment_number = 'Informe qual parcela está pagando.'
    }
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
      insurance_period: isInsurance ? values.insurancePeriod : null,
      installment_number: usesInstallments ? installmentNumber : null,
      installments_count: usesInstallments ? installmentsCount : null,
    },
  }
}
