/** Envelope de erro estável da API (doc. mestre §8.1). */
export interface ApiErrorBody {
  error: {
    code: string
    message: string
    fields?: Record<string, string[]>
    correlation_id?: string | null
  }
}

export const NETWORK_ERROR_CODE = 'network_error'

const FALLBACK_MESSAGE = 'Não foi possível concluir a operação. Tente novamente.'

export class ApiError extends Error {
  readonly status: number
  readonly code: string
  readonly fields: Record<string, string[]>
  readonly correlationId: string | null

  constructor(
    status: number,
    code: string,
    message: string,
    fields: Record<string, string[]> = {},
    correlationId: string | null = null,
  ) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
    this.fields = fields
    this.correlationId = correlationId
  }

  static fromResponse(status: number, body: unknown): ApiError {
    if (isApiErrorBody(body)) {
      const { code, message, fields, correlation_id } = body.error
      return new ApiError(status, code, message, fields ?? {}, correlation_id ?? null)
    }

    return new ApiError(status, 'http_error', FALLBACK_MESSAGE)
  }

  static network(): ApiError {
    return new ApiError(
      0,
      NETWORK_ERROR_CODE,
      'Sem conexão com o servidor. Verifique sua internet e tente novamente.',
    )
  }

  get isUnauthenticated(): boolean {
    return this.status === 401
  }

  get isValidation(): boolean {
    return this.status === 422
  }

  /** Primeira mensagem de validação de um campo, se houver. */
  fieldError(field: string): string | undefined {
    return this.fields[field]?.[0]
  }
}

function isApiErrorBody(body: unknown): body is ApiErrorBody {
  if (typeof body !== 'object' || body === null || !('error' in body)) {
    return false
  }

  const error = (body as { error: unknown }).error

  return (
    typeof error === 'object' &&
    error !== null &&
    typeof (error as { code?: unknown }).code === 'string' &&
    typeof (error as { message?: unknown }).message === 'string'
  )
}
