import type { AmountBasis, Earning, EarningInput, Platform, Shift } from '../../lib/api/contracts'
import { parseDecimalInput, toDecimalInput } from '../../lib/decimalInput'

const MONEY_FRACTION_DIGITS = 2
const DISTANCE_FRACTION_DIGITS = 3
const MINUTES_PER_HOUR = 60

/** Estado bruto do formulário: tudo como texto digitado. */
export interface EarningFormValues {
  workDate: string
  platform: Platform
  shift: Shift
  amount: string
  amountBasis: AmountBasis
  tips: string
  ridesCount: string
  distanceKm: string
  hours: string
  minutes: string
}

export type EarningFormErrors = Partial<Record<keyof EarningInput, string>>

export function emptyEarningForm(today: string): EarningFormValues {
  return {
    workDate: today,
    platform: 'uber',
    shift: 'morning',
    amount: '',
    // Padrão do Rota Livre: o valor informado é o líquido recebido.
    amountBasis: 'net',
    tips: '',
    ridesCount: '',
    distanceKm: '',
    hours: '',
    minutes: '',
  }
}

export function earningToForm(earning: Earning): EarningFormValues {
  const hours = Math.floor(earning.worked_minutes / MINUTES_PER_HOUR)
  const minutes = earning.worked_minutes % MINUTES_PER_HOUR

  return {
    workDate: earning.work_date,
    platform: earning.platform,
    shift: earning.shift,
    amount: toDecimalInput(earning.amount),
    amountBasis: earning.amount_basis,
    tips: toDecimalInput(earning.tips),
    ridesCount: earning.rides_count === 0 ? '' : String(earning.rides_count),
    distanceKm: toDecimalInput(earning.distance_km),
    hours: hours === 0 ? '' : String(hours),
    minutes: minutes === 0 ? '' : String(minutes),
  }
}

type ParseResult = { ok: true; input: EarningInput } | { ok: false; errors: EarningFormErrors }

/**
 * Converte o formulário no contrato da API. Apenas normaliza formatos; os
 * limites e regras de negócio são validados pelo backend.
 */
export function parseEarningForm(values: EarningFormValues): ParseResult {
  const errors: EarningFormErrors = {}

  const amount = parseDecimalInput(values.amount, MONEY_FRACTION_DIGITS)
  if (amount === null) {
    errors.amount = 'Informe o valor, por exemplo 187,50.'
  }

  const tips = parseOptionalDecimal(values.tips, MONEY_FRACTION_DIGITS)
  if (tips === undefined) {
    errors.tips = 'Valor de gorjeta inválido.'
  }

  const distance = parseOptionalDecimal(values.distanceKm, DISTANCE_FRACTION_DIGITS)
  if (distance === undefined) {
    errors.distance_km = 'Quilometragem inválida.'
  }

  const rides = parseOptionalInteger(values.ridesCount)
  if (rides === undefined) {
    errors.rides_count = 'Informe um número inteiro de corridas.'
  }

  const hours = parseOptionalInteger(values.hours)
  const minutes = parseOptionalInteger(values.minutes)
  if (hours === undefined || minutes === undefined || (minutes ?? 0) >= MINUTES_PER_HOUR) {
    errors.worked_minutes = 'Informe horas e minutos válidos (minutos de 0 a 59).'
  }

  if (Object.keys(errors).length > 0 || amount === null) {
    return { ok: false, errors }
  }

  const workedMinutes =
    hours === null && minutes === null ? null : (hours ?? 0) * MINUTES_PER_HOUR + (minutes ?? 0)

  return {
    ok: true,
    input: {
      work_date: values.workDate,
      platform: values.platform,
      shift: values.shift,
      amount,
      amount_basis: values.amountBasis,
      tips: tips ?? null,
      rides_count: rides ?? null,
      distance_km: distance ?? null,
      worked_minutes: workedMinutes,
    },
  }
}

/** null = campo vazio; undefined = conteúdo inválido. */
function parseOptionalDecimal(raw: string, fractionDigits: number): string | null | undefined {
  if (raw.trim() === '') return null
  return parseDecimalInput(raw, fractionDigits) ?? undefined
}

function parseOptionalInteger(raw: string): number | null | undefined {
  const value = raw.trim()
  if (value === '') return null
  return /^\d+$/.test(value) ? Number(value) : undefined
}
