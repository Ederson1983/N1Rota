import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AppRoutes } from '../../app/App'
import { ToastProvider } from '../../components/ui/toast/ToastProvider'
import type { BillingOverview } from '../../lib/api/contracts'
import { SessionProvider } from '../session/SessionProvider'

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const USER = { id: 'u1', name: 'Ana', email: 'ana@example.com', email_verified: true }
const CONTEXT = {
  tenant: { id: 't1', display_name: 'Ana', timezone: 'America/Sao_Paulo', today: '2026-10-15' },
  membership: { role: 'owner' },
  profiles: [{ id: 'p1', profile_type: 'owner', status: 'active' }],
}

function renderWith(billing: BillingOverview) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL) => {
      const url = String(input)
      if (url === '/api/v1/me') return Promise.resolve(json(200, { data: USER }))
      if (url === '/api/v1/tenant-context') return Promise.resolve(json(200, { data: CONTEXT }))
      if (url === '/api/v1/billing/subscription') {
        return Promise.resolve(json(200, { data: billing }))
      }
      return Promise.resolve(json(404, { error: { code: 'not_found', message: 'x' } }))
    }),
  )

  return render(
    <MemoryRouter initialEntries={['/assinatura']}>
      <ToastProvider>
        <SessionProvider>
          <AppRoutes />
        </SessionProvider>
      </ToastProvider>
    </MemoryRouter>,
  )
}

const NOT_ENFORCED = { level: 'full', reason: 'billing_not_enforced', enforced: false } as const
const NO_GATEWAY = {
  available: false,
  simulated: false,
  provider: null,
  requires_document: false,
  payment_methods: [],
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('SubscriptionPage', () => {
  it('fase gratuita sem planos publicados: acesso gratuito, sem preço nem contratação', async () => {
    renderWith({
      access: NOT_ENFORCED,
      gateway: NO_GATEWAY,
      subscription: null,
      plans: [],
    })

    expect(await screen.findByText('Acesso gratuito nesta fase de lançamento')).toBeVisible()
    expect(screen.getByText(/Nenhuma cobrança está sendo realizada no momento/)).toBeVisible()
    expect(screen.getByText(/cobrança ainda não está habilitada/)).toBeVisible()
    expect(screen.queryByText('Nenhum plano disponível')).toBeNull()
    expect(screen.queryByRole('button', { name: /Assinar/ })).toBeNull()
    expect(screen.queryByText(/R\$/)).toBeNull()
    expect(screen.queryByText('Ambiente de simulação')).toBeNull()
  })

  it('plano ativo sem provedor: preço só como valor previsto e nenhum botão de contratação', async () => {
    renderWith({
      access: NOT_ENFORCED,
      gateway: NO_GATEWAY,
      subscription: null,
      plans: [
        {
          code: 'n1rota-mensal',
          name: 'N1Rota mensal',
          description: null,
          price_amount: '29.90',
          currency: 'BRL',
          billing_interval: 'month',
        },
      ],
    })

    expect(await screen.findByText('Acesso gratuito nesta fase de lançamento')).toBeVisible()
    expect(screen.getByText(/Valor previsto da assinatura mensal futura/)).toBeVisible()
    expect(screen.getByText(/sujeito à confirmação comercial/)).toBeVisible()
    expect(screen.queryByRole('button', { name: /Assinar/ })).toBeNull()
    expect(screen.queryByRole('checkbox')).toBeNull()
  })

  it('ambiente simulado é identificado e transações aparecem como simuladas', async () => {
    renderWith({
      access: { level: 'full', reason: 'subscription_active', enforced: true },
      gateway: {
        available: true,
        simulated: true,
        provider: 'simulated',
        requires_document: false,
        payment_methods: [],
      },
      plans: [],
      subscription: {
        id: 's1',
        status: 'active',
        plan: {
          code: 'teste',
          name: 'Plano de teste',
          description: null,
          price_amount: '10.00',
          currency: 'BRL',
          billing_interval: 'month',
        },
        provider: 'simulated',
        is_simulated: true,
        current_period_start: '2026-10-12T10:00:00+00:00',
        current_period_end: '2026-11-12T10:00:00+00:00',
        canceled_at: null,
        ended_at: null,
        contract: {
          price_amount: '10.00',
          currency: 'BRL',
          billing_interval: 'month',
          contracted_at: '2026-10-12T09:00:00+00:00',
          billing_anchor_day: 12,
          document: { title: 'Contrato de Assinatura', version: 1, body_hash: 'abc' },
        },
        cancellation: { requested_at: null, effective_at: null, source: null },
        next_charge_at: '2026-11-12T10:00:00+00:00',
        actions: {
          can_cancel: true,
          can_revoke_cancellation: false,
          can_withdraw: true,
          withdrawal_until: '2026-10-19T10:00:00+00:00',
          can_change_plan: false,
          can_update_payment_method: false,
        },
        history: [
          {
            from_status: null,
            to_status: 'pending',
            source: 'user',
            reason: null,
            occurred_at: '2026-10-12T09:00:00+00:00',
          },
          {
            from_status: 'pending',
            to_status: 'active',
            source: 'provider',
            reason: null,
            occurred_at: '2026-10-12T10:00:00+00:00',
          },
        ],
        transactions: [
          {
            id: 't1',
            status: 'succeeded',
            amount: '10.00',
            currency: 'BRL',
            is_simulated: true,
            failure_reason: null,
            occurred_at: '2026-10-12T10:00:00+00:00',
          },
        ],
      },
    })

    expect(await screen.findByText('Ambiente de simulação')).toBeVisible()
    expect(screen.getByText(/Nenhum pagamento real é processado/)).toBeVisible()
    expect(screen.getByText('12/10/2026 a 12/11/2026')).toBeVisible()

    const payments = screen.getByRole('region', { name: 'Pagamentos' })
    expect(within(payments).getByText('Simulada — sem cobrança real')).toBeVisible()
    expect(within(payments).getByText(/Aprovado na simulação/)).toBeVisible()
    expect(
      within(screen.getByRole('region', { name: 'Contrato' })).getByText(
        'Contrato de Assinatura — versão 1',
      ),
    ).toBeVisible()
    expect(screen.getByRole('button', { name: 'Desistir da contratação' })).toBeVisible()

    const contract = screen.getByRole('region', { name: 'Contrato' })
    expect(within(contract).getByText('Mensal')).toBeVisible()
    expect(within(contract).getByText('Automática ao fim de cada período')).toBeVisible()
    expect(within(contract).getByRole('button', { name: 'Cancelar assinatura' })).toBeVisible()
    expect(within(contract).getByRole('link', { name: 'Falar com o suporte' })).toHaveAttribute(
      'href',
      'mailto:nissilab.tech@gmail.com?subject=Assinatura%20N1Rota',
    )
  })
})
