/**
 * Conversão de valores digitados no padrão brasileiro para a string decimal
 * aceita pela API. É apenas normalização de entrada, não cálculo.
 *
 *   "1.234,56" → "1234.56"   "87,5" → "87.5"   "150" → "150"   "12.50" → "12.50"
 *
 * Entradas ambíguas ou malformadas ("12..5", "1.2.3") são rejeitadas em vez
 * de reinterpretadas, para nunca registrar um valor diferente do pretendido.
 */
const DIGITS = /^\d+$/
const GROUPED_THOUSANDS = /^\d{1,3}(\.\d{3})+$/
const THOUSANDS_GROUP_LENGTH = 3

export function parseDecimalInput(raw: string, maxFractionDigits: number): string | null {
  const compact = raw.trim().replace(/^R\$/i, '').replace(/\s/g, '')

  if (compact === '') {
    return null
  }

  const [integerPart, fractionPart, ...rest] = compact.includes(',')
    ? compact.split(',')
    : splitDotDecimal(compact, maxFractionDigits)

  if (rest.length > 0) {
    return null
  }

  const integer = normalizeInteger(integerPart)
  if (integer === null) {
    return null
  }

  if (fractionPart === undefined) {
    return integer
  }

  return DIGITS.test(fractionPart) && fractionPart.length <= maxFractionDigits
    ? `${integer}.${fractionPart}`
    : null
}

/**
 * Sem vírgula, um único ponto seguido de até N dígitos (exceto exatamente 3)
 * é separador decimal ("12.50"); caso contrário é separador de milhar ("1.234").
 */
function splitDotDecimal(value: string, maxFractionDigits: number): string[] {
  const parts = value.split('.')
  const looksDecimal =
    parts.length === 2 &&
    parts[1].length > 0 &&
    parts[1].length <= maxFractionDigits &&
    parts[1].length !== THOUSANDS_GROUP_LENGTH

  return looksDecimal ? parts : [value]
}

function normalizeInteger(value: string): string | null {
  if (DIGITS.test(value)) return value
  if (GROUPED_THOUSANDS.test(value)) return value.replace(/\./g, '')
  return null
}

/** Exibição de uma string decimal da API em campo de edição ("187.35" → "187,35"). */
export function toDecimalInput(value: string | null | undefined): string {
  if (value === null || value === undefined || Number(value) === 0) {
    return ''
  }

  return value.replace('.', ',')
}
