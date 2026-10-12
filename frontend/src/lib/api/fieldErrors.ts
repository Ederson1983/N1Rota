import type { ApiError } from './ApiError'

/** Primeira mensagem de validação por campo, restrita aos campos do formulário. */
export function fieldErrors<K extends string>(
  error: ApiError,
  fields: readonly K[],
): Partial<Record<K, string>> {
  const errors: Partial<Record<K, string>> = {}

  for (const field of fields) {
    const message = error.fieldError(field)
    if (message) errors[field] = message
  }

  return errors
}
