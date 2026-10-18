import { describe, expect, it } from 'vitest'
import { emptyCostForm, insuranceMonthlyPreview, parseCostForm } from './costFormModel'

const base = { ...emptyCostForm('2026-10-15'), category: 'vehicle_insurance' as const }

describe('seguro do veículo no formulário de custo', () => {
  it('anual à vista: equivalente mensal é valor ÷ 12 e não há parcelas', () => {
    const values = { ...base, amount: '2.400,00', insurancePeriod: 'annual' as const }
    expect(insuranceMonthlyPreview(values)).toBe(200)
    const parsed = parseCostForm(values)
    expect(parsed.ok && parsed.input).toMatchObject({
      category: 'vehicle_insurance',
      amount: '2400.00',
      insurance_period: 'annual',
      installment_number: null,
      installments_count: null,
      fuel_liters: null,
    })
  })

  it('anual parcelado: o gasto é só a parcela; o equivalente usa o total do ciclo', () => {
    const values = {
      ...base,
      amount: '240',
      insurancePeriod: 'annual' as const,
      installmentNumber: '3',
      installmentsCount: '10',
    }
    expect(insuranceMonthlyPreview(values)).toBe(200)
    const parsed = parseCostForm(values)
    expect(parsed.ok && parsed.input).toMatchObject({
      amount: '240',
      installment_number: 3,
      installments_count: 10,
    })
  })

  it('mensal: equivalente é o próprio valor e parcelas são ignoradas', () => {
    const values = { ...base, amount: '210', installmentNumber: '1', installmentsCount: '4' }
    expect(insuranceMonthlyPreview(values)).toBe(210)
    const parsed = parseCostForm(values)
    expect(parsed.ok && parsed.input).toMatchObject({
      insurance_period: 'monthly',
      installment_number: null,
      installments_count: null,
    })
  })

  it('rejeita parcela maior que o total ou total fora de 2 a 12', () => {
    const annual = { ...base, amount: '100', insurancePeriod: 'annual' as const }
    expect(
      parseCostForm({ ...annual, installmentNumber: '5', installmentsCount: '4' }),
    ).toMatchObject({
      ok: false,
      errors: { installment_number: expect.any(String) },
    })
    expect(
      parseCostForm({ ...annual, installmentNumber: '1', installmentsCount: '13' }),
    ).toMatchObject({
      ok: false,
      errors: { installments_count: expect.any(String) },
    })
  })

  it('outras categorias não enviam campos do seguro', () => {
    const parsed = parseCostForm({
      ...base,
      category: 'toll',
      amount: '12,40',
      insurancePeriod: 'annual',
    })
    expect(parsed.ok && parsed.input).toMatchObject({
      insurance_period: null,
      installment_number: null,
      installments_count: null,
    })
  })
})
