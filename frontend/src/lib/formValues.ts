import { parseDecimalInput } from './decimalInput'

/**
 * Leitura de campos numéricos de formulário. Retorna `undefined` quando o
 * conteúdo é inválido (para o formulário marcar o erro) e `null` quando vazio.
 */
export function optionalDecimal(raw: string, digits = 2): string | null | undefined {
  if (raw.trim() === '') return null
  return parseDecimalInput(raw, digits) ?? undefined
}

export function requiredDecimal(raw: string, digits = 2): string | undefined {
  return parseDecimalInput(raw, digits) ?? undefined
}

export function optionalInteger(raw: string): number | null | undefined {
  const value = raw.trim()
  if (value === '') return null
  return /^\d+$/.test(value) ? Number(value) : undefined
}
