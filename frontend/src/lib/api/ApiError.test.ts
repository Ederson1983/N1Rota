import { describe, expect, it } from 'vitest'
import { ApiError } from './ApiError'

describe('ApiError', () => {
  it('lê o envelope de erro estável da API', () => {
    const error = ApiError.fromResponse(422, {
      error: {
        code: 'validation_failed',
        message: 'Verifique os campos destacados.',
        fields: { amount: ['Informe um valor maior que zero.'] },
        correlation_id: 'abc-123',
      },
    })

    expect(error.isValidation).toBe(true)
    expect(error.code).toBe('validation_failed')
    expect(error.fieldError('amount')).toBe('Informe um valor maior que zero.')
    expect(error.correlationId).toBe('abc-123')
  })

  it('usa mensagem genérica para respostas fora do contrato', () => {
    const error = ApiError.fromResponse(502, '<html>Bad gateway</html>')

    expect(error.code).toBe('http_error')
    expect(error.message).not.toContain('html')
  })
})
