import { useState } from 'react'
import { ApiError } from '../api/ApiError'
import { fieldErrors } from '../api/fieldErrors'

export type FieldErrors<K extends string> = Partial<Record<K, string>>

/**
 * Estado de envio de formulário: erros por campo (validação local ou 422 da
 * API), erro geral e indicador de envio.
 */
export function useFormSubmit<K extends string>(fields: readonly K[]) {
  const [errors, setErrors] = useState<FieldErrors<K>>({})
  const [formError, setFormError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)

  async function submit(
    localErrors: FieldErrors<K>,
    action: () => Promise<void>,
  ): Promise<boolean> {
    setFormError(null)
    setErrors(localErrors)
    if (Object.keys(localErrors).length > 0) return false

    setSubmitting(true)
    try {
      await action()
      return true
    } catch (caught) {
      const apiError = caught instanceof ApiError ? caught : ApiError.network()
      if (apiError.isValidation) setErrors(fieldErrors(apiError, fields))
      else setFormError(apiError.message)
      return false
    } finally {
      setSubmitting(false)
    }
  }

  return { errors, formError, submitting, submit }
}
