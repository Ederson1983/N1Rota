import type { FinancialSettings, FinancialSettingsInput } from '../../lib/api/contracts'
import { parseDecimalInput, toDecimalInput } from '../../lib/decimalInput'

const MONEY_DIGITS = 2
const PERCENT_DIGITS = 2

export const SETTINGS_FIELDS = [
  'desired_income',
  'include_personal_expenses',
  'personal_expenses_monthly',
  'debt_installments_monthly',
  'operating_costs_monthly',
  'taxes_monthly',
  'reserve_percentage',
  'platform_rate',
  'planned_workdays',
  'month',
] as const satisfies readonly (keyof FinancialSettingsInput)[]

export interface SettingsFormValues {
  desiredIncome: string
  includePersonalExpenses: boolean
  personalExpenses: string
  debtInstallments: string
  operatingCosts: string
  taxes: string
  reservePercentage: string
  platformRate: string
  plannedWorkdays: string
}

export type SettingsFormErrors = Partial<Record<keyof FinancialSettingsInput, string>>

/**
 * Formulário vazio: sem valores fictícios. Os exemplos do Rota Livre
 * (3.000, 22 dias, 10%, 22%, DAS 75,90) aparecem apenas como placeholder.
 */
export function emptySettingsForm(): SettingsFormValues {
  return {
    desiredIncome: '',
    includePersonalExpenses: true,
    personalExpenses: '',
    debtInstallments: '',
    operatingCosts: '',
    taxes: '',
    reservePercentage: '',
    platformRate: '',
    plannedWorkdays: '',
  }
}

export function settingsToForm(settings: FinancialSettings): SettingsFormValues {
  return {
    desiredIncome: toDecimalInput(settings.desired_income),
    includePersonalExpenses: settings.include_personal_expenses,
    personalExpenses: toDecimalInput(settings.personal_expenses_monthly),
    debtInstallments: toDecimalInput(settings.debt_installments_monthly),
    operatingCosts: toDecimalInput(settings.operating_costs_monthly),
    taxes: toDecimalInput(settings.taxes_monthly),
    // Zero é um valor válido e explícito para percentuais.
    reservePercentage: settings.reserve_percentage.replace('.', ','),
    platformRate: settings.platform_rate.replace('.', ','),
    plannedWorkdays: String(settings.planned_workdays),
  }
}

type ParseResult =
  { ok: true; input: FinancialSettingsInput } | { ok: false; errors: SettingsFormErrors }

export function parseSettingsForm(values: SettingsFormValues, month: string): ParseResult {
  const errors: SettingsFormErrors = {}

  const required = (
    raw: string,
    digits: number,
    field: keyof FinancialSettingsInput,
    message: string,
  ) => {
    const parsed = parseDecimalInput(raw, digits)
    if (parsed === null) errors[field] = message
    return parsed ?? '0'
  }

  const optional = (raw: string, field: keyof FinancialSettingsInput) => {
    if (raw.trim() === '') return '0'
    const parsed = parseDecimalInput(raw, MONEY_DIGITS)
    if (parsed === null) errors[field] = 'Valor inválido.'
    return parsed ?? '0'
  }

  const desiredIncome = required(
    values.desiredIncome,
    MONEY_DIGITS,
    'desired_income',
    'Informe a renda desejada (pode ser 0).',
  )
  const reserve = required(
    values.reservePercentage,
    PERCENT_DIGITS,
    'reserve_percentage',
    'Informe a reserva em % (pode ser 0).',
  )
  const rate = required(
    values.platformRate,
    PERCENT_DIGITS,
    'platform_rate',
    'Informe a taxa em % (pode ser 0).',
  )

  const workdays = values.plannedWorkdays.trim()
  if (!/^\d+$/.test(workdays)) {
    errors.planned_workdays = 'Informe quantos dias pretende trabalhar no mês.'
  }

  const input: FinancialSettingsInput = {
    month,
    desired_income: desiredIncome,
    include_personal_expenses: values.includePersonalExpenses,
    // O valor é guardado mesmo quando não incluído, para não se perder ao reativar.
    personal_expenses_monthly: optional(values.personalExpenses, 'personal_expenses_monthly'),
    debt_installments_monthly: optional(values.debtInstallments, 'debt_installments_monthly'),
    operating_costs_monthly: optional(values.operatingCosts, 'operating_costs_monthly'),
    taxes_monthly: optional(values.taxes, 'taxes_monthly'),
    reserve_percentage: reserve,
    platform_rate: rate,
    planned_workdays: Number(workdays),
  }

  return Object.keys(errors).length > 0 ? { ok: false, errors } : { ok: true, input }
}
