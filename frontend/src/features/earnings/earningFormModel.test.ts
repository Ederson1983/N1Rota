import { describe, expect, it } from 'vitest'
import type { Earning } from '../../lib/api/contracts'
import { earningToForm, emptyEarningForm, parseEarningForm } from './earningFormModel'

const TODAY = '2026-10-15'

describe('parseEarningForm', () => {
  it('monta o contrato da API a partir do formulário', () => {
    const result = parseEarningForm({
      ...emptyEarningForm(TODAY),
      amount: '187,35',
      tips: '12,65',
      ridesCount: '14',
      distanceKm: '152,4',
      hours: '8',
      minutes: '30',
    })

    expect(result).toEqual({
      ok: true,
      input: {
        work_date: TODAY,
        platform: 'uber',
        shift: 'morning',
        amount: '187.35',
        amount_basis: 'net',
        tips: '12.65',
        rides_count: 14,
        distance_km: '152.4',
        worked_minutes: 510,
      },
    })
  })

  it('envia campos opcionais vazios como null', () => {
    const result = parseEarningForm({ ...emptyEarningForm(TODAY), amount: '100' })

    expect(result.ok && result.input).toMatchObject({
      tips: null,
      rides_count: null,
      distance_km: null,
      worked_minutes: null,
    })
  })

  it('aponta erros de formato por campo', () => {
    const result = parseEarningForm({
      ...emptyEarningForm(TODAY),
      amount: '',
      ridesCount: '2,5',
      minutes: '75',
    })

    expect(result.ok).toBe(false)
    if (!result.ok) {
      expect(Object.keys(result.errors).sort()).toEqual(['amount', 'rides_count', 'worked_minutes'])
    }
  })
})

describe('earningToForm', () => {
  it('converte um ganho existente para edição', () => {
    const earning: Earning = {
      id: 'e1',
      profile_id: 'p1',
      work_date: '2026-10-10',
      platform: 'ninety_nine',
      shift: 'night',
      amount: '99.90',
      amount_basis: 'gross',
      tips: '0.00',
      received_total: '99.90',
      rides_count: 0,
      distance_km: '0.000',
      worked_minutes: 125,
      created_at: null,
      updated_at: null,
    }

    expect(earningToForm(earning)).toMatchObject({
      amount: '99,90',
      amountBasis: 'gross',
      tips: '',
      ridesCount: '',
      hours: '2',
      minutes: '5',
    })
  })
})
