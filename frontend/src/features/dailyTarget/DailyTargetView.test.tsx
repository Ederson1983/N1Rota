import { render, screen, within } from '@testing-library/react'
import { describe, expect, it } from 'vitest'
import type { DailyTargetResult, FinancialSettings } from '../../lib/api/contracts'
import { DailyTargetView } from './DailyTargetView'

const normalize = (text: string | null) => (text ?? '').replace(/\s/g, ' ')

const SETTINGS: FinancialSettings = {
  effective_from: '2026-10',
  desired_income: '3000.00',
  include_personal_expenses: true,
  personal_expenses_monthly: '1500.00',
  debt_installments_monthly: '500.00',
  operating_costs_monthly: '1450.00',
  taxes_monthly: '75.90',
  reserve_percentage: '10.00',
  platform_rate: '22.00',
  planned_workdays: 22,
}

/** Saída real da API para o cenário C1 da auditoria (DailyTargetApiTest). */
const C1: DailyTargetResult = {
  policy_version: 'regua-v1',
  status: 'met_today',
  components: {
    desired_income: '3000.00',
    personal_expenses: '1500.00',
    debt_installments: '500.00',
    operating_costs: '1450.00',
    taxes: '75.90',
    reserve: '300.00',
  },
  monthly_need: '6825.90',
  monthly_gross_equivalent: '8751.15',
  base_daily_target: '310.27',
  base_daily_target_gross: '397.78',
  received_month: '610.00',
  received_before_today: '260.00',
  received_today: '350.00',
  gross_converted_month: '0.00',
  remaining_month: '6215.90',
  planned_workdays: 22,
  worked_days_before_today: 1,
  remaining_planned_days: 21,
  adjusted_daily_target: '312.66',
  remaining_today: '0.00',
  today_progress_percent: 111,
}

describe('DailyTargetView', () => {
  it('apresenta meta de hoje, status textual e componentes da necessidade', () => {
    render(<DailyTargetView result={C1} settings={SETTINGS} />)

    const today = screen.getByRole('region', { name: 'Meta de hoje' })
    expect(normalize(today.textContent)).toContain('R$ 312,66')
    expect(today).toHaveTextContent('Meta de hoje atingida')
    expect(within(today).getByRole('progressbar')).toHaveAttribute('aria-valuenow', '100')

    expect(normalize(document.body.textContent)).toContain('R$ 6.825,90')
    expect(normalize(document.body.textContent)).toContain('R$ 8.751,15')
    expect(screen.getByText('Reserva (10% da renda)')).toBeInTheDocument()
    expect(screen.getByText(/Política de cálculo regua-v1./)).toBeInTheDocument()
    expect(document.body.textContent).not.toContain('homologação')
  })

  it('identifica componentes cadastrados e estimados', () => {
    render(
      <DailyTargetView
        result={C1}
        settings={SETTINGS}
        sources={{
          personal_expenses: 'structured',
          debt_installments: 'estimate',
          operating_costs: 'structured',
          taxes: 'estimate',
        }}
      />,
    )

    expect(screen.getAllByText('Cadastrado')).toHaveLength(2)
    expect(screen.getAllByText('Estimativa')).toHaveLength(2)
  })

  it('explica o estado sem dias restantes, sem meta fictícia', () => {
    render(
      <DailyTargetView
        result={{
          ...C1,
          status: 'no_days_left',
          adjusted_daily_target: null,
          remaining_today: null,
          today_progress_percent: null,
          remaining_planned_days: 0,
        }}
        settings={SETTINGS}
      />,
    )

    const region = screen.getByRole('region', { name: 'Situação do mês' })
    expect(region).toHaveTextContent('Sem dias planejados restantes')
    expect(within(region).queryByRole('progressbar')).toBeNull()
  })

  it('omite despesas pessoais quando não incluídas', () => {
    render(
      <DailyTargetView
        result={{ ...C1, components: { ...C1.components, personal_expenses: null } }}
        settings={{ ...SETTINGS, include_personal_expenses: false }}
      />,
    )

    expect(screen.queryByText('Despesas pessoais fixas')).toBeNull()
  })
})
