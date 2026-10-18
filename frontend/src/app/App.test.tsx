import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ToastProvider } from '../components/ui/toast/ToastProvider'
import { SessionProvider } from '../features/session/SessionProvider'
import { AppRoutes } from './App'

type Handler = (url: string, init?: RequestInit) => Response

function jsonResponse(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function mockApi(handler: Handler) {
  const fetchMock = vi.fn((input: RequestInfo | URL, init?: RequestInit) =>
    Promise.resolve(handler(String(input), init)),
  )
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

function renderApp(path: string) {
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

const unauthenticated = jsonResponse(401, {
  error: { code: 'unauthenticated', message: 'Sua sessão expirou.', correlation_id: 'c1' },
})

const USER = { id: 'u1', name: 'Ana Souza', email: 'ana@example.com', email_verified: false }
const CONTEXT = {
  tenant: {
    id: 't1',
    display_name: 'Ana Souza',
    timezone: 'America/Sao_Paulo',
    today: '2026-10-15',
  },
  membership: { role: 'owner' },
  profiles: [{ id: 'p1', profile_type: 'renter', status: 'active' }],
}
const EMPTY_SUMMARY = {
  period: { month: '2026-10', start: '2026-10-01', end: '2026-10-31' },
  totals: {
    entries_count: 0,
    worked_days: 0,
    amount_total: '0.00',
    tips_total: '0.00',
    received_total: '0.00',
    rides_count: 0,
    distance_km: '0.000',
    worked_minutes: 0,
  },
  by_amount_basis: { net: '0.00', gross: '0.00' },
  by_platform: [],
  costs: { entries_count: 0, amount_total: '0.00', fuel_liters: '0.000', by_category: [] },
  results: {
    platform_rate_configured: false,
    received_net: '0.00',
    unconverted_gross_amount: '0.00',
    work_costs_total: '0.00',
    operating_result: '0.00',
    operating_result_per_km: null,
    final_balance: '0.00',
  },
  vehicle: { maintenance_total: '0.00', rental_paid_total: '0.00' },
  personal_expenses: {
    planned_total: '0.00',
    paid_total: '0.00',
    pending_total: '0.00',
    overdue_total: '0.00',
    overdue_count: 0,
    by_category: [],
  },
  debts: {
    month_due_total: '0.00',
    month_paid_total: '0.00',
    month_due_count: 0,
    month_paid_count: 0,
    outstanding_balance: '0.00',
    overdue_total: '0.00',
    overdue_count: 0,
  },
}
const UNCONFIGURED_TARGET = {
  month: '2026-10',
  configured: false,
  settings: null,
  result: null,
  sources: null,
}

describe('App', () => {
  beforeEach(() => {
    document.cookie = 'XSRF-TOKEN=token-de-teste'
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('redireciona visitante para o login', async () => {
    mockApi(() => unauthenticated)

    renderApp('/ganhos')

    expect(await screen.findByRole('heading', { name: 'Entrar no N1Rota' })).toBeInTheDocument()
  })

  it('exibe erro genérico de credenciais sem indicar o campo', async () => {
    mockApi((url) =>
      url.endsWith('/auth/login')
        ? jsonResponse(422, {
            error: {
              code: 'validation_failed',
              message: 'Verifique os campos destacados.',
              fields: { email: ['E-mail ou senha incorretos.'] },
            },
          })
        : unauthenticated,
    )
    const user = userEvent.setup()

    renderApp('/entrar')
    await user.type(await screen.findByLabelText('E-mail'), 'ana@example.com')
    await user.type(screen.getByLabelText('Senha'), 'errada123')
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('E-mail ou senha incorretos.')
  })

  it('envia o token CSRF e abre o dashboard após o login', async () => {
    let authenticated = false
    const fetchMock = mockApi((url) => {
      if (url.endsWith('/auth/login')) {
        authenticated = true
        return jsonResponse(200, { data: USER })
      }
      if (!authenticated) return unauthenticated
      if (url.endsWith('/tenant-context')) return jsonResponse(200, { data: CONTEXT })
      if (url.includes('/daily-target')) return jsonResponse(200, { data: UNCONFIGURED_TARGET })
      if (url.includes('/dashboard')) return jsonResponse(200, { data: EMPTY_SUMMARY })
      return jsonResponse(404, { error: { code: 'not_found', message: 'Não encontrado.' } })
    })
    const user = userEvent.setup()

    renderApp('/entrar')
    await user.type(await screen.findByLabelText('E-mail'), 'ana@example.com')
    await user.type(screen.getByLabelText('Senha'), 'senha12345')
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByRole('heading', { name: 'Dashboard' })).toBeInTheDocument()
    expect(await screen.findByText('Nenhum lançamento neste mês')).toBeInTheDocument()
    expect(await screen.findByText(/Configure sua Meta do Dia/)).toBeInTheDocument()

    const loginCall = fetchMock.mock.calls.find(([url]) => String(url).endsWith('/auth/login'))
    const headers = loginCall?.[1]?.headers as Record<string, string>
    expect(headers['X-XSRF-TOKEN']).toBe('token-de-teste')
    expect(loginCall?.[1]?.credentials).toBe('same-origin')
  })

  it('mostra apenas os módulos do perfil ativo, todos navegáveis', async () => {
    mockApi((url) => {
      if (url.endsWith('/me')) return jsonResponse(200, { data: USER })
      if (url.endsWith('/tenant-context')) return jsonResponse(200, { data: CONTEXT })
      if (url.includes('/daily-target')) return jsonResponse(200, { data: UNCONFIGURED_TARGET })
      return jsonResponse(200, { data: EMPTY_SUMMARY })
    })

    renderApp('/')

    const nav = (await screen.findAllByRole('navigation', { name: 'Módulos' }))[0]
    // Perfil alugado: "Aluguel semanal" visível; "Manutenção" (somente carro próprio) oculta.
    expect(nav).toHaveTextContent('Aluguel semanal')
    expect(nav).not.toHaveTextContent('Manutenção')
    // Todos os 13 módulos entregues: nenhum item "Em breve".
    expect(nav).not.toHaveTextContent('Em breve')
    // Módulos entregues na Sprint 02 são links navegáveis.
    for (const name of [
      'Meta do Dia',
      'Metas',
      'Custos operacionais',
      'Despesas pessoais',
      'Dívidas & parcelas',
      'Aluguel semanal',
      'MEI & impostos',
      'Relatórios',
      'Meu perfil',
    ]) {
      expect(within(nav).getByRole('link', { name })).toBeInTheDocument()
    }
  })

  it('cadastro envia o telefone opcional e mostra o erro do campo', async () => {
    const bodies: Record<string, unknown>[] = []
    mockApi((url, init) => {
      if (url.endsWith('/auth/register')) {
        bodies.push(JSON.parse(String(init?.body)) as Record<string, unknown>)
        return jsonResponse(422, {
          error: {
            code: 'validation_failed',
            message: 'Verifique os campos destacados.',
            fields: { phone: ['Informe um telefone brasileiro com DDD, fixo ou celular.'] },
          },
        })
      }
      return unauthenticated
    })
    const user = userEvent.setup()

    renderApp('/cadastro')
    await user.type(await screen.findByLabelText('Seu nome'), 'Ana Souza')
    await user.type(screen.getByLabelText('E-mail'), 'ana@example.com')
    await user.type(screen.getByLabelText('Telefone/WhatsApp (opcional)'), '(20) 1234')
    await user.type(screen.getByLabelText('Senha'), 'senha12345')
    await user.type(screen.getByLabelText('Confirme a senha'), 'senha12345')
    await user.click(screen.getByRole('button', { name: 'Começar →' }))

    expect(await screen.findByText(/Informe um telefone brasileiro com DDD/)).toBeVisible()
    expect(bodies[0]).toMatchObject({ phone: '(20) 1234' })

    // Sem telefone, o campo nem é enviado (opcional).
    await user.clear(screen.getByLabelText('Telefone/WhatsApp (opcional)'))
    await user.click(screen.getByRole('button', { name: 'Começar →' }))
    await vi.waitFor(() => expect(bodies).toHaveLength(2))
    expect(bodies[1]).not.toHaveProperty('phone')
  })

  it('Meu perfil mostra o telefone formatado e permite removê-lo', async () => {
    const puts: Record<string, unknown>[] = []
    const verified = { ...USER, email_verified: true, phone: '+5511912345678' }
    const context = {
      ...CONTEXT,
      tenant: { ...CONTEXT.tenant, city: null, platforms: [] },
    }
    mockApi((url, init) => {
      if (url.endsWith('/me')) return jsonResponse(200, { data: verified })
      if (url.endsWith('/tenant-context')) return jsonResponse(200, { data: context })
      if (url.endsWith('/account') && init?.method === 'PUT') {
        puts.push(JSON.parse(String(init.body)) as Record<string, unknown>)
        return jsonResponse(200, { data: context })
      }
      return jsonResponse(404, { error: { code: 'not_found', message: 'Não encontrado.' } })
    })
    const user = userEvent.setup()

    renderApp('/perfil')
    const field = await screen.findByLabelText('Telefone/WhatsApp (opcional)')
    expect(field).toHaveValue('(11) 91234-5678')

    await user.clear(field)
    await user.click(screen.getByRole('button', { name: 'Salvar dados' }))

    await vi.waitFor(() => expect(puts).toHaveLength(1))
    expect(puts[0]).toMatchObject({ phone: null })
  })
})
