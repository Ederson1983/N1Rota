import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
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

type Sent = { method: string; url: string; body: Record<string, unknown> }

function renderWith(
  billing: BillingOverview,
  onWrite: (sent: Sent) => Response = () => json(404, { error: { code: 'x', message: 'x' } }),
) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      const method = init?.method ?? 'GET'
      if (method !== 'GET') {
        return Promise.resolve(
          onWrite({
            method,
            url,
            body: JSON.parse(String(init?.body ?? '{}')) as Record<string, unknown>,
          }),
        )
      }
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
  it('aviso de revogação informa data de encerramento e mantém a licença gratuita ativa', async () => {
    renderWith({
      access: { level: 'full', reason: 'courtesy_active', enforced: true },
      gateway: NO_GATEWAY,
      subscription: null,
      plans: [],
      license: {
        kind: 'courtesy',
        status: 'active',
        months: null,
        starts_at: '2026-10-20T12:00:00Z',
        ends_at: null,
        ended_at: null,
        revocation: { notice_at: '2026-10-20T12:00:00Z', effective_at: '2026-10-27T12:00:00Z' },
      },
    })
    expect(await screen.findByText('Licença gratuita ativa')).toBeVisible()
    expect(screen.getByText(/Encerramento da cortesia previsto para/)).toHaveTextContent(
      '27/10/2026',
    )
    expect(screen.getByText(/Seu acesso completo permanece/)).toBeVisible()
    expect(screen.queryByRole('button', { name: /Assinar|Contratar/ })).toBeNull()
  })
  it.each([6, 12, null] as const)(
    'licença gratuita %s mostra validade sem contratação ou conversão automática',
    async (months) => {
      renderWith({
        access: { level: 'full', reason: 'courtesy_active', enforced: true },
        gateway: { ...NO_GATEWAY, available: true },
        subscription: null,
        plans: [
          {
            code: 'mensal',
            name: 'N1Rota Mensal',
            description: null,
            price_amount: '29.90',
            currency: 'BRL',
            billing_interval: 'month',
          },
        ],
        license: {
          kind: 'courtesy',
          status: 'active',
          months,
          starts_at: '2026-10-20T12:00:00Z',
          ends_at: months === null ? null : '2027-04-20T12:00:00Z',
          ended_at: null,
        },
      })
      expect(await screen.findByText('Licença gratuita ativa')).toBeVisible()
      expect(screen.getByText(/não gera cobranças nem se transforma automaticamente/)).toBeVisible()
      expect(
        screen.getAllByText(months === null ? 'Prazo indeterminado' : 'Prazo determinado').length,
      ).toBeGreaterThan(0)
      expect(screen.queryByRole('checkbox')).toBeNull()
      expect(screen.queryByRole('button', { name: /Assinar|Contratar/ })).toBeNull()
    },
  )

  it.each(['expired', 'revoked'] as const)(
    'licença %s informa preservação sem oferecer cobrança indisponível',
    async (status) => {
      renderWith({
        access: { level: 'read_only', reason: 'courtesy_expired', enforced: true },
        gateway: NO_GATEWAY,
        subscription: null,
        plans: [],
        license: {
          kind: 'courtesy',
          status,
          months: 6,
          starts_at: '2026-04-20T12:00:00Z',
          ends_at: '2026-10-20T12:00:00Z',
          ended_at: '2026-10-20T12:00:00Z',
        },
      })
      expect(await screen.findByText('Licença gratuita encerrada')).toBeVisible()
      expect(screen.getByText(/Seus dados foram preservados/)).toBeVisible()
      expect(screen.queryByRole('button', { name: /Assinar|Contratar/ })).toBeNull()
    },
  )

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

  it('checkout Asaas: condições antes da confirmação expressa, CPF só na contratação', async () => {
    const assign = vi.fn()
    vi.stubGlobal('location', { ...window.location, assign })
    const sent: Sent[] = []
    renderWith(
      {
        access: { level: 'read_only', reason: 'no_subscription', enforced: true },
        gateway: {
          available: true,
          simulated: false,
          provider: 'asaas',
          requires_document: true,
          payment_methods: ['credit_card', 'pix'],
        },
        subscription: null,
        plans: [
          {
            code: 'n1rota-mensal',
            name: 'N1Rota Mensal',
            description: null,
            price_amount: '29.90',
            currency: 'BRL',
            billing_interval: 'month',
          },
        ],
      },
      (request) => {
        sent.push(request)
        return json(201, { data: { checkout_url: 'https://www.asaas.com/i/fatura' } })
      },
    )
    const user = userEvent.setup()

    const summary = await screen.findByRole('region', { name: 'Condições da contratação' })
    expect(within(summary).getByText(/automática no cartão de crédito a cada mês/)).toBeVisible()
    expect(within(summary).getByText(/acesso completo por 7 dias após o vencimento/)).toBeVisible()
    expect(within(summary).getByText(/mantém o acesso até o fim do período já pago/)).toBeVisible()
    expect(screen.getByRole('link', { name: 'Contrato de Assinatura' })).toBeVisible()
    expect(screen.getByRole('link', { name: 'Política de Privacidade' })).toBeVisible()

    const submit = screen.getByRole('button', { name: /^Contratar por R\$\s29,90 por mês$/ })
    expect(submit).toBeDisabled()

    await user.click(screen.getByLabelText(/Pix \(você paga a cobrança de cada mês\)/))
    expect(within(summary).getByText(/mensal por Pix/)).toBeVisible()
    await user.type(screen.getByLabelText('CPF ou CNPJ do pagador'), '529.982.247-25')
    expect(submit).toBeDisabled()
    await user.click(screen.getByLabelText(/Confirmo a contratação nas condições acima/))
    expect(submit).toBeEnabled()

    await user.click(submit)
    await vi.waitFor(() => expect(assign).toHaveBeenCalledWith('https://www.asaas.com/i/fatura'))
    expect(sent[0]).toMatchObject({
      method: 'POST',
      url: '/api/v1/billing/subscription',
      body: {
        plan_code: 'n1rota-mensal',
        accept_terms: true,
        payment_method: 'pix',
        document: '52998224725',
      },
    })
  })

  it('pagamento em atraso: tolerância informada e troca para Pix na próxima cobrança', async () => {
    const sent: Sent[] = []
    renderWith(
      {
        access: {
          level: 'full',
          reason: 'grace_period',
          enforced: true,
          grace_until: '2026-11-26T03:00:00+00:00',
          grace_days: 7,
        },
        gateway: {
          available: true,
          simulated: false,
          provider: 'asaas',
          requires_document: true,
          payment_methods: ['credit_card', 'pix'],
        },
        plans: [],
        subscription: {
          id: 's1',
          status: 'past_due',
          plan: {
            code: 'n1rota-mensal',
            name: 'N1Rota Mensal',
            description: null,
            price_amount: '29.90',
            currency: 'BRL',
            billing_interval: 'month',
          },
          provider: 'asaas',
          payment_method: 'credit_card',
          is_simulated: false,
          current_period_start: '2026-10-18T03:00:00+00:00',
          current_period_end: '2026-11-18T03:00:00+00:00',
          canceled_at: null,
          ended_at: null,
          contract: {
            price_amount: '29.90',
            currency: 'BRL',
            billing_interval: 'month',
            contracted_at: '2026-10-18T12:00:00+00:00',
            billing_anchor_day: 18,
            document: null,
          },
          cancellation: { requested_at: null, effective_at: null, source: null },
          next_charge_at: '2026-11-18T03:00:00+00:00',
          actions: {
            can_cancel: true,
            can_revoke_cancellation: false,
            can_withdraw: false,
            withdrawal_until: null,
            can_change_plan: false,
            can_update_payment_method: true,
          },
          history: [],
          transactions: [],
        },
      },
      (request) => {
        sent.push(request)
        return json(200, { data: { checkout_url: null } })
      },
    )
    const user = userEvent.setup()

    expect(await screen.findByText('Pagamento em aberto')).toBeVisible()
    expect(screen.getByText(/acesso completo até o fim de 25\/11\/2026/)).toBeVisible()
    const contract = screen.getByRole('region', { name: 'Contrato' })
    expect(within(contract).getByText('Automática no cartão a cada mês')).toBeVisible()

    await user.click(within(contract).getByRole('button', { name: 'Pagar com Pix' }))
    expect(screen.getByText(/Vale a partir da próxima cobrança, sem cobrança extra/)).toBeVisible()
    await user.click(screen.getByRole('button', { name: 'Trocar forma de pagamento' }))

    await vi.waitFor(() => expect(sent).toHaveLength(1))
    expect(sent[0]).toMatchObject({
      method: 'PUT',
      url: '/api/v1/billing/subscription/payment-method',
      body: { payment_method: 'pix', confirm: true },
    })
  })
})
