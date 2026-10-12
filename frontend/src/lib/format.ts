/**
 * Formatação pt-BR exclusivamente para exibição. Os valores de origem
 * permanecem como strings decimais vindas da API.
 */
const LOCALE = 'pt-BR'
const MINUTES_PER_HOUR = 60

const currencyFormatter = new Intl.NumberFormat(LOCALE, { style: 'currency', currency: 'BRL' })
const integerFormatter = new Intl.NumberFormat(LOCALE, { maximumFractionDigits: 0 })
const distanceFormatter = new Intl.NumberFormat(LOCALE, { maximumFractionDigits: 1 })

const shortDateFormatter = new Intl.DateTimeFormat(LOCALE, {
  weekday: 'short',
  day: '2-digit',
  month: '2-digit',
  timeZone: 'UTC',
})

const monthFormatter = new Intl.DateTimeFormat(LOCALE, {
  month: 'long',
  year: 'numeric',
  timeZone: 'UTC',
})

export function formatCurrency(value: string | number): string {
  return currencyFormatter.format(Number(value))
}

/** Valor monetário sem centavos e sem símbolo, para espaços estreitos (ex.: grade da semana). */
export function formatCompactMoney(value: string | number): string {
  return integerFormatter.format(Number(value))
}

export function formatInteger(value: number): string {
  return integerFormatter.format(value)
}

export function formatDistance(km: string | number): string {
  return `${distanceFormatter.format(Number(km))} km`
}

/** 510 → "8h30"; 45 → "45min"; 0 → "0h". */
export function formatDuration(totalMinutes: number): string {
  const hours = Math.floor(totalMinutes / MINUTES_PER_HOUR)
  const minutes = totalMinutes % MINUTES_PER_HOUR

  if (hours === 0 && minutes > 0) {
    return `${minutes}min`
  }

  return minutes === 0 ? `${hours}h` : `${hours}h${String(minutes).padStart(2, '0')}`
}

/** Datas civis (YYYY-MM-DD) tratadas em UTC para não deslocar o dia. */
export function formatShortDate(isoDate: string): string {
  return shortDateFormatter.format(parseCivilDate(isoDate))
}

/** "2026-10" → "outubro de 2026" */
export function formatMonth(month: string): string {
  return monthFormatter.format(parseCivilDate(`${month}-01`))
}

/** "outubro de 2026" → "Outubro de 2026" (sem capitalizar preposições). */
export function capitalize(text: string): string {
  return text.charAt(0).toLocaleUpperCase(LOCALE) + text.slice(1)
}

export function parseCivilDate(isoDate: string): Date {
  const [year, month, day] = isoDate.split('-').map(Number)
  return new Date(Date.UTC(year, month - 1, day))
}

/** Desloca uma competência "YYYY-MM" em N meses. */
export function shiftMonth(month: string, offset: number): string {
  const date = parseCivilDate(`${month}-01`)
  date.setUTCMonth(date.getUTCMonth() + offset)

  return `${date.getUTCFullYear()}-${String(date.getUTCMonth() + 1).padStart(2, '0')}`
}
