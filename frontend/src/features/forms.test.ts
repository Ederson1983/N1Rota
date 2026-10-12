import { describe, expect, it } from 'vitest'
import type { FinancialSettings, GoalTargets } from '../lib/api/contracts'
import { parseCostForm, emptyCostForm } from './costs/costFormModel'
import {
  parseSettingsForm,
  settingsToForm,
  emptySettingsForm,
} from './dailyTarget/settingsFormModel'
import { parseGoalsForm, targetsToForm } from './goals/goalsFormModel'

describe('parseSettingsForm', () => {
  it('converte o formulário para o contrato da API', () => {
    const result = parseSettingsForm(
      {
        ...emptySettingsForm(),
        desiredIncome: '3.000,00',
        personalExpenses: '1500',
        debtInstallments: '500',
        operatingCosts: '1.450',
        taxes: '75,90',
        reservePercentage: '10',
        platformRate: '22',
        plannedWorkdays: '22',
      },
      '2026-10',
    )

    expect(result).toEqual({
      ok: true,
      input: {
        month: '2026-10',
        desired_income: '3000.00',
        include_personal_expenses: true,
        personal_expenses_monthly: '1500',
        debt_installments_monthly: '500',
        operating_costs_monthly: '1450',
        taxes_monthly: '75.90',
        reserve_percentage: '10',
        platform_rate: '22',
        planned_workdays: 22,
      },
    })
  })

  it('aceita zero e exige os campos obrigatórios', () => {
    const zeros = parseSettingsForm(
      {
        ...emptySettingsForm(),
        desiredIncome: '0',
        reservePercentage: '0',
        platformRate: '0',
        plannedWorkdays: '1',
      },
      '2026-10',
    )
    expect(zeros.ok).toBe(true)

    const missing = parseSettingsForm(emptySettingsForm(), '2026-10')
    expect(missing.ok).toBe(false)
    if (!missing.ok) {
      expect(Object.keys(missing.errors).sort()).toEqual([
        'desired_income',
        'planned_workdays',
        'platform_rate',
        'reserve_percentage',
      ])
    }
  })

  it('preserva percentuais zero ao editar', () => {
    const settings: FinancialSettings = {
      effective_from: '2026-10',
      desired_income: '3000.00',
      include_personal_expenses: false,
      personal_expenses_monthly: '0.00',
      debt_installments_monthly: '0.00',
      operating_costs_monthly: '0.00',
      taxes_monthly: '0.00',
      reserve_percentage: '0.00',
      platform_rate: '22.50',
      planned_workdays: 20,
    }

    expect(settingsToForm(settings)).toMatchObject({
      reservePercentage: '0,00',
      platformRate: '22,50',
      includePersonalExpenses: false,
    })
  })
})

describe('parseGoalsForm', () => {
  const empty: GoalTargets = {
    monthly_received: null,
    monthly_gross_revenue: null,
    monthly_operating_result: null,
    monthly_distance_km: null,
    monthly_rides: null,
    monthly_worked_minutes: null,
    monthly_savings: null,
    weekly_received: null,
    daily_received: null,
  }

  it('campos vazios viram metas não definidas e horas viram minutos', () => {
    const result = parseGoalsForm({
      ...targetsToForm(empty),
      monthly_received: '6.000',
      monthly_rides: '400',
      monthly_hours: '7,5',
    })

    expect(result).toEqual({
      ok: true,
      targets: {
        ...empty,
        monthly_received: '6000',
        monthly_rides: 400,
        monthly_worked_minutes: 450,
      },
    })
  })

  it('rejeita valores zero ou malformados', () => {
    const result = parseGoalsForm({
      ...targetsToForm(empty),
      daily_received: '0',
      monthly_rides: '2,5',
    })

    expect(result.ok).toBe(false)
  })
})

describe('parseCostForm', () => {
  it('envia litros apenas para combustível', () => {
    const fuel = parseCostForm({
      ...emptyCostForm('2026-10-15'),
      amount: '250,37',
      fuelLiters: '41,5',
    })
    expect(fuel.ok && fuel.input.fuel_liters).toBe('41.5')

    const toll = parseCostForm({
      ...emptyCostForm('2026-10-15'),
      category: 'toll',
      amount: '12,40',
      fuelLiters: '41,5',
    })
    expect(toll.ok && toll.input.fuel_liters).toBeNull()
  })

  it('exige valor válido', () => {
    expect(parseCostForm({ ...emptyCostForm('2026-10-15'), amount: '12..5' }).ok).toBe(false)
  })
})
