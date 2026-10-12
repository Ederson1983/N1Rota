import { describe, expect, it } from 'vitest'
import {
  capitalize,
  formatCurrency,
  formatDuration,
  formatMonth,
  formatShortDate,
  shiftMonth,
} from './format'

/** Intl usa espaço não separável entre "R$" e o número. */
const normalizeSpaces = (value: string) => value.replace(/\s/g, ' ')

describe('format', () => {
  it('formata moeda em reais', () => {
    expect(normalizeSpaces(formatCurrency('1234.5'))).toBe('R$ 1.234,50')
  })

  it.each([
    [0, '0h'],
    [45, '45min'],
    [60, '1h'],
    [510, '8h30'],
    [605, '10h05'],
  ])('formata %i minutos como %s', (minutes, expected) => {
    expect(formatDuration(minutes)).toBe(expected)
  })

  it('não desloca datas civis por fuso horário', () => {
    expect(formatShortDate('2026-10-01')).toContain('01/10')
  })

  it('formata e navega entre competências', () => {
    expect(formatMonth('2026-10')).toBe('outubro de 2026')
    expect(capitalize(formatMonth('2026-10'))).toBe('Outubro de 2026')
    expect(shiftMonth('2026-01', -1)).toBe('2025-12')
    expect(shiftMonth('2026-12', 1)).toBe('2027-01')
  })
})
