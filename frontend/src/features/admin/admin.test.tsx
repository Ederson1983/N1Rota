import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AppRoutes } from '../../app/App'
import { ToastProvider } from '../../components/ui/toast/ToastProvider'
import { SessionProvider } from '../session/SessionProvider'

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const unauthenticated = () =>
  json(401, { error: { code: 'unauthenticated', message: 'Sem sessão.', correlation_id: 'c' } })

const VIEWER = {
  id: 'a1',
  name: 'Vera',
  email: 'vera@nissitech.test',
  role: 'viewer',
  role_label: 'Consulta',
  can_manage_accounts: false,
  permissions: [] as string[],
  simulated_by_default: true,
}

const MANAGER = {
  ...VIEWER,
  id: 'a2',
  name: 'Mário',
  role: 'manager',
  role_label: 'Gestor',
  can_manage_accounts: true,
  permissions: [
    'manage_accounts',
    'write_notes',
    'manage_subscriptions',
    'handle_privacy_requests',
  ],
}

const OVERVIEW = {
  filters: { from: '2026-09-16', to: '2026-10-15', simulated: true, plan: null, origin: null },
  gateway: { name: 'simulated', simulated: true },
  billing_enforced: false,
  activity: { active_now: 2, active_today: 7 },
  customers: {
    accounts: 3,
    subscribers_by_status: {
      pending: 1,
      active: 2,
      past_due: 0,
      suspended: 0,
      canceled: 0,
      expired: 0,
    },
    new_subscribers: 2,
    reactivated: 0,
    paying_at_start: 0,
    paying_at_end: 2,
    cancellations_requested: 0,
    cancellations_effective: 0,
  },
  mrr: {
    current: '59.80',
    start: '0.00',
    end: '59.80',
    movement: {
      new: '59.80',
      reactivation: '0.00',
      expansion: '0.00',
      contraction: '0.00',
      churned: '0.00',
    },
    evolution: Array.from({ length: 12 }, (_, index) => ({
      month: `2026-${String(index + 1).padStart(2, '0')}`,
      mrr: index === 9 ? '59.80' : '0.00',
    })),
  },
  churn: { customer_rate: null, gross_revenue_rate: null, net_revenue_rate: null },
  revenue: {
    charges_count: 2,
    received: { count: 2, amount: '59.80' },
    pending: { count: 0, amount: '0.00' },
    declined: { count: 0, amount: '0.00' },
    refunded: { count: 0, amount: '0.00' },
    net_received: '59.80',
  },
  conversion: { identified: 0, paid: 0, rate: null },
  alerts: [
    { level: 'warning', code: 'past_due', message: '1 assinatura(s) com pagamento pendente.' },
  ],
}

const ACCOUNT = {
  id: 'u1',
  name: 'Ana Motorista',
  email: 'ana@example.com',
  status: 'active',
  email_verified: true,
  created_at: '2026-10-12T10:00:00+00:00',
  subscription: {
    id: null,
    status: 'none',
    plan_code: null,
    plan_name: null,
    price_amount: null,
    billing_interval: null,
    current_period_end: null,
    cancel_at: null,
    is_simulated: null,
  },
  origin: { channel: 'app', utm_source: null },
  open_privacy_requests: 0,
  deletion_requested: false,
}

function mockApi(handler: (method: string, url: string) => Response | undefined) {
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      if (url.startsWith('/sanctum/csrf-cookie')) return Promise.resolve(new Response(null))
      return Promise.resolve(handler(init?.method ?? 'GET', url) ?? unauthenticated())
    }),
  )
}

function renderAt(path: string) {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <ToastProvider>
        <SessionProvider>
          <AppRoutes />
        </SessionProvider>
      </ToastProvider>
    </MemoryRouter>,
  )
}

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('painel Nissitech', () => {
  it('sem sessão do painel mostra o login restrito e entra', async () => {
    let loggedIn = false
    mockApi((method, url) => {
      if (method === 'POST' && url === '/api/v1/admin/auth/login') {
        loggedIn = true
        return json(200, { data: VIEWER })
      }
      if (url === '/api/v1/admin/me' && loggedIn) return json(200, { data: VIEWER })
      if (url.startsWith('/api/v1/admin/accounts') && loggedIn) {
        return json(200, { data: [ACCOUNT], meta: { current_page: 1, last_page: 1, total: 1 } })
      }
    })

    renderAt('/admin/clientes')

    expect(await screen.findByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
    await userEvent.type(screen.getByLabelText('E-mail'), 'vera@nissitech.test')
    await userEvent.type(screen.getByLabelText('Senha'), 'segredo')
    await userEvent.click(screen.getByRole('button', { name: 'Entrar no painel' }))

    expect(await screen.findByRole('link', { name: 'Ana Motorista' })).toBeVisible()
    expect(screen.getByRole('cell', { name: 'Sem assinatura' })).toBeVisible()
    expect(screen.getByText('1 cliente(s)')).toBeVisible()
    expect(screen.getByRole('cell', { name: 'Cadastro no app' })).toBeVisible()
  })

  it('visão geral mostra indicadores, alertas e deixa claro que os dados são simulados', async () => {
    mockApi((_method, url) => {
      if (url === '/api/v1/admin/me') return json(200, { data: VIEWER })
      if (url.startsWith('/api/v1/admin/overview')) {
        expect(url).toContain('simulados=1')
        return json(200, { data: OVERVIEW })
      }
      if (url === '/api/v1/admin/plans')
        return json(200, { data: [], meta: { test_plans_allowed: true } })
    })

    renderAt('/admin')

    expect(await screen.findByText('Dados simulados')).toBeVisible()
    expect(screen.getAllByText(/59,80/).length).toBeGreaterThan(0)
    expect(screen.getByText('1 assinatura(s) com pagamento pendente.')).toBeVisible()
    expect(screen.getByRole('link', { name: 'Contratos e termos' })).toBeVisible()
    expect(screen.getByText('Ativos agora')).toBeVisible()
    expect(screen.getByText('uso nos últimos 5 min (não é presença em tempo real)')).toBeVisible()
    expect(screen.getByText('Ativos hoje')).toBeVisible()
    expect(screen.getByText('motoristas desde 00h (Brasília)')).toBeVisible()
    expect(screen.getByText('3 contas cadastradas')).toBeVisible()
    // Sem base de cálculo, a taxa não vira 0%.
    expect(screen.getAllByText('—').length).toBeGreaterThan(0)
  })

  it('consulta não vê ações de assinatura; gestor vê cancelamento e cenários simulados', async () => {
    const subscription = {
      id: 's1',
      customer: { id: 'u1', name: 'Ana Motorista', email: 'ana@example.com' },
      plan: { code: 'teste', name: 'Plano de teste' },
      status: 'active',
      provider: 'simulated',
      is_simulated: true,
      provider_subscription_ref: 'sim_sub_1',
      price_amount: '29.90',
      currency: 'BRL',
      billing_interval: 'month',
      current_period_start: '2026-10-01T10:00:00+00:00',
      current_period_end: '2026-11-01T10:00:00+00:00',
      cancel_requested_at: null,
      cancel_at: null,
      cancel_source: null,
      canceled_at: null,
      created_at: '2026-10-01T09:00:00+00:00',
      last_payment: { status: 'succeeded', occurred_at: '2026-10-01T10:00:00+00:00' },
      pending_payments: 0,
      history: [],
      transactions: [],
      webhooks: [],
      simulations: ['payment_succeeded', 'payment_failed'],
    }
    let profile = VIEWER
    mockApi((_method, url) => {
      if (url === '/api/v1/admin/me') return json(200, { data: profile })
      if (url === '/api/v1/admin/subscriptions/s1') return json(200, { data: subscription })
      if (url.startsWith('/api/v1/admin/notes')) return json(200, { data: [] })
    })

    const view = renderAt('/admin/assinaturas/s1')
    expect(await screen.findAllByText('Seu papel permite apenas consulta.')).toHaveLength(2)
    expect(screen.queryByRole('button', { name: 'Cancelar assinatura' })).toBeNull()
    view.unmount()

    profile = MANAGER
    renderAt('/admin/assinaturas/s1')
    expect(await screen.findByRole('button', { name: 'Cancelar assinatura' })).toBeVisible()
    expect(screen.getByRole('button', { name: 'Aplicar cenário (simulação)' })).toBeVisible()
    expect(screen.getByText('Assinatura simulada')).toBeVisible()
  })

  it('papel de consulta não vê o formulário de suspensão', async () => {
    mockApi((_method, url) => {
      if (url === '/api/v1/admin/me') return json(200, { data: VIEWER })
      if (url === '/api/v1/admin/accounts/u1')
        return json(200, { data: { ...ACCOUNT, history: [], privacy_requests: [] } })
      if (url.startsWith('/api/v1/admin/notes')) return json(200, { data: [] })
    })

    renderAt('/admin/clientes/u1')

    expect(await screen.findAllByText('Seu papel permite apenas consulta.')).toHaveLength(2)
    expect(screen.queryByRole('button', { name: 'Suspender conta' })).toBeNull()
    expect(screen.getByText('Nenhum evento de assinatura ou pagamento.')).toBeVisible()
    // Conta antiga: sem telefone e sem atividade registrada.
    expect(screen.getByText('Não informado')).toBeVisible()
    expect(screen.getByText('Sem atividade registrada')).toBeVisible()
    expect(screen.queryByRole('link', { name: 'Abrir WhatsApp' })).toBeNull()
  })

  it('ficha mostra telefone, WhatsApp só para celular e última atividade em Brasília', async () => {
    let contact: { phone: string; whatsapp_url: string | null; last_seen_at: string } = {
      phone: '+5511912345678',
      whatsapp_url: 'https://wa.me/5511912345678',
      last_seen_at: '2026-10-18T02:30:00Z',
    }
    mockApi((_method, url) => {
      if (url === '/api/v1/admin/me') return json(200, { data: VIEWER })
      if (url === '/api/v1/admin/accounts/u1')
        return json(200, { data: { ...ACCOUNT, ...contact, history: [], privacy_requests: [] } })
      if (url.startsWith('/api/v1/admin/notes')) return json(200, { data: [] })
    })

    const view = renderAt('/admin/clientes/u1')
    expect(await screen.findByText(/\(11\) 91234-5678/)).toBeVisible()
    const link = screen.getByRole('link', { name: 'Abrir WhatsApp' })
    expect(link).toHaveAttribute('href', 'https://wa.me/5511912345678')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
    // 02:30 UTC do dia 18 = 23:30 de Brasília do dia 17.
    expect(screen.getByText('17/10/2026, 23:30 (Brasília)')).toBeVisible()
    view.unmount()

    contact = { phone: '+551132345678', whatsapp_url: null, last_seen_at: '2026-10-18T02:30:00Z' }
    renderAt('/admin/clientes/u1')
    expect(await screen.findByText('(11) 3234-5678')).toBeVisible()
    expect(screen.queryByRole('link', { name: 'Abrir WhatsApp' })).toBeNull()
  })

  it('programa de avaliação: localiza a conta, bloqueia e-mail não confirmado e concede 30 dias', async () => {
    const posts: { url: string; body: unknown }[] = []
    const overview = {
      slots: { max: 5, active: 1, available: 4 },
      access_enforced: false,
      grants: [
        {
          id: 'g1',
          user_id: 'u9',
          user_name: 'Bia',
          user_email: 'bia@example.com',
          days: 15,
          status: 'active',
          starts_at: '2026-10-20T12:00:00+00:00',
          ends_at: '2026-11-04T12:00:00+00:00',
          granted_by: 'Mário',
          revoked_at: null,
          revoked_by: null,
          revoke_reason: null,
          created_at: '2026-10-20T12:00:00+00:00',
          feedback_versions: 1,
        },
      ],
      feedback: [
        {
          id: 'f1',
          grant_id: 'g1',
          user_name: 'Bia',
          user_email: 'bia@example.com',
          version: 1,
          overall: 4,
          ease: 5,
          features: 'partial',
          difficulties: '<script>alert(1)</script>',
          suggestions: null,
          comment: null,
          created_at: '2026-10-21T12:00:00+00:00',
        },
      ],
    }
    const candidate = (verified: boolean) => ({
      user_id: verified ? 'u2' : 'u3',
      name: verified ? 'Ana' : 'Caio',
      email: verified ? 'ana@example.com' : 'caio@example.com',
      user_status: 'active',
      email_verified: verified,
      created_at: '2026-10-19T12:00:00+00:00',
      subscription_status: 'none',
      has_paid_access: false,
      current_grant: null,
      grants_count: 0,
    })
    vi.stubGlobal(
      'fetch',
      vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        const method = init?.method ?? 'GET'
        if (url.startsWith('/sanctum/csrf-cookie')) return Promise.resolve(new Response(null))
        if (method === 'POST') posts.push({ url, body: JSON.parse(String(init?.body)) })
        if (url === '/api/v1/admin/me') {
          return Promise.resolve(
            json(200, {
              data: { ...MANAGER, permissions: [...MANAGER.permissions, 'manage_evaluations'] },
            }),
          )
        }
        if (url === '/api/v1/admin/evaluation')
          return Promise.resolve(json(200, { data: overview }))
        if (url.includes('/admin/evaluation/lookup')) {
          return Promise.resolve(json(200, { data: candidate(url.includes('ana%40example.com')) }))
        }
        if (method === 'POST' && url === '/api/v1/admin/evaluation/grants') {
          return Promise.resolve(json(201, { data: { id: 'g2' } }))
        }
        return Promise.resolve(unauthenticated())
      }),
    )
    const user = userEvent.setup()
    renderAt('/admin/avaliacao')

    expect(await screen.findByRole('heading', { name: 'Programa de Avaliação' })).toBeVisible()
    expect(await screen.findByText('1 de 5')).toBeVisible()
    expect(screen.getByText(/Cobrança desativada: o período registra a participação/)).toBeVisible()
    // Avaliação exibida como texto (escapada), nunca executada.
    expect(screen.getByText('<script>alert(1)</script>', { exact: false })).toBeVisible()

    await user.type(screen.getByLabelText('E-mail usado no cadastro'), 'caio@example.com')
    await user.click(screen.getByRole('button', { name: 'Localizar' }))
    expect(await screen.findByText(/ainda não confirmou o e-mail/)).toBeVisible()
    expect(screen.queryByRole('button', { name: 'Conceder acesso de avaliação' })).toBeNull()

    await user.clear(screen.getByLabelText('E-mail usado no cadastro'))
    await user.type(screen.getByLabelText('E-mail usado no cadastro'), 'ana@example.com')
    await user.click(screen.getByRole('button', { name: 'Localizar' }))
    await user.click(await screen.findByRole('button', { name: 'Conceder acesso de avaliação' }))
    await user.click(await screen.findByRole('button', { name: 'Conceder' }))

    await vi.waitFor(() =>
      expect(posts).toContainEqual({
        url: '/api/v1/admin/evaluation/grants',
        body: { user_id: 'u2', days: 30 },
      }),
    )
  })
})
