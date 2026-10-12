import { describe, expect, it } from 'vitest'
import { parseDecimalInput, toDecimalInput } from './decimalInput'

describe('parseDecimalInput', () => {
  it.each([
    ['187,35', '187.35'],
    ['1.234,56', '1234.56'],
    ['R$ 1.234,56', '1234.56'],
    ['87,5', '87.5'],
    ['150', '150'],
    ['12.50', '12.50'],
    ['1.234', '1234'],
    [' 0,10 ', '0.10'],
  ])('converte "%s" para "%s"', (raw, expected) => {
    expect(parseDecimalInput(raw, 2)).toBe(expected)
  })

  it.each(['', 'abc', '-5', '10,555', '1,2,3', '12..5', '1.2.3', '12.34,5', ',50', '5,'])(
    'rejeita "%s"',
    (raw) => {
      expect(parseDecimalInput(raw, 2)).toBeNull()
    },
  )

  it('aceita três casas para quilometragem', () => {
    expect(parseDecimalInput('152,375', 3)).toBe('152.375')
  })
})

describe('toDecimalInput', () => {
  it('formata valores da API para edição', () => {
    expect(toDecimalInput('187.35')).toBe('187,35')
  })

  it('omite zero e vazio', () => {
    expect(toDecimalInput('0.00')).toBe('')
    expect(toDecimalInput(null)).toBe('')
  })
})
