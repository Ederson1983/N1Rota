import type { GoalTargets } from '../../lib/api/contracts'
import { parseDecimalInput, toDecimalInput } from '../../lib/decimalInput'

const MONEY_DIGITS = 2
const DISTANCE_DIGITS = 3
const HOURS_DIGITS = 1
const MINUTES_PER_HOUR = 60

type MoneyTarget =
  | 'monthly_received'
  | 'monthly_gross_revenue'
  | 'monthly_operating_result'
  | 'monthly_savings'
  | 'weekly_received'
  | 'daily_received'

export const MONEY_TARGETS: readonly MoneyTarget[] = [
  'monthly_received',
  'monthly_gross_revenue',
  'monthly_operating_result',
  'monthly_savings',
  'weekly_received',
  'daily_received',
]

/** Valores digitados; horas em decimal (ex.: "180" ou "7,5"), enviadas em minutos. */
export type GoalsFormValues = Record<
  MoneyTarget | 'monthly_distance_km' | 'monthly_rides' | 'monthly_hours',
  string
>

export type GoalsFormErrors = Partial<Record<keyof GoalsFormValues, string>>

export function targetsToForm(targets: GoalTargets): GoalsFormValues {
  const minutes = targets.monthly_worked_minutes

  return {
    monthly_received: toDecimalInput(targets.monthly_received),
    monthly_gross_revenue: toDecimalInput(targets.monthly_gross_revenue),
    monthly_operating_result: toDecimalInput(targets.monthly_operating_result),
    monthly_savings: toDecimalInput(targets.monthly_savings),
    weekly_received: toDecimalInput(targets.weekly_received),
    daily_received: toDecimalInput(targets.daily_received),
    monthly_distance_km: toDecimalInput(targets.monthly_distance_km),
    monthly_rides: targets.monthly_rides === null ? '' : String(targets.monthly_rides),
    monthly_hours: minutes === null ? '' : String(minutes / MINUTES_PER_HOUR).replace('.', ','),
  }
}

type ParseResult = { ok: true; targets: GoalTargets } | { ok: false; errors: GoalsFormErrors }

/** Campo vazio = meta não definida (null). */
export function parseGoalsForm(values: GoalsFormValues): ParseResult {
  const errors: GoalsFormErrors = {}

  const decimal = (field: keyof GoalsFormValues, digits: number): string | null => {
    const raw = values[field].trim()
    if (raw === '') return null
    const parsed = parseDecimalInput(raw, digits)
    if (parsed === null || Number(parsed) <= 0) errors[field] = 'Informe um valor maior que zero.'
    return parsed
  }

  const money = Object.fromEntries(
    MONEY_TARGETS.map((field) => [field, decimal(field, MONEY_DIGITS)]),
  ) as Record<MoneyTarget, string | null>

  const distance = decimal('monthly_distance_km', DISTANCE_DIGITS)
  const hours = decimal('monthly_hours', HOURS_DIGITS)

  let rides: number | null = null
  const ridesRaw = values.monthly_rides.trim()
  if (ridesRaw !== '') {
    if (/^\d+$/.test(ridesRaw) && Number(ridesRaw) > 0) rides = Number(ridesRaw)
    else errors.monthly_rides = 'Informe um número inteiro de corridas.'
  }

  if (Object.keys(errors).length > 0) {
    return { ok: false, errors }
  }

  return {
    ok: true,
    targets: {
      ...money,
      monthly_distance_km: distance,
      monthly_rides: rides,
      // Conversão de unidade (horas → minutos), não regra financeira.
      monthly_worked_minutes: hours === null ? null : Math.round(Number(hours) * MINUTES_PER_HOUR),
    },
  }
}
