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
  can_manage_accounts: false,
}

const ACCOUNT = {
  id: 'u1',
  name: 'Ana Motorista',
  email: 'ana@example.com',
  status: 'active',
  email_verified: true,
  created_at: '2026-10-12T10:00:00+00:00',
  subscription: { status: 'none', plan_code: null, current_period_end: null, is_simulated: null },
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

    renderAt('/admin')

    expect(await screen.findByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
    await userEvent.type(screen.getByLabelText('E-mail'), 'vera@nissitech.test')
    await userEvent.type(screen.getByLabelText('Senha'), 'segredo')
    await userEvent.click(screen.getByRole('button', { name: 'Entrar no painel' }))

    expect(await screen.findByRole('link', { name: 'Ana Motorista' })).toBeVisible()
    expect(screen.getByRole('cell', { name: 'Sem assinatura' })).toBeVisible()
    expect(screen.getByText('1 conta(s)')).toBeVisible()
  })

  it('papel de consulta não vê o formulário de suspensão', async () => {
    mockApi((_method, url) => {
      if (url === '/api/v1/admin/me') return json(200, { data: VIEWER })
      if (url === '/api/v1/admin/accounts/u1')
        return json(200, { data: { ...ACCOUNT, history: [] } })
    })

    renderAt('/admin/contas/u1')

    expect(await screen.findByText('Seu papel permite apenas consulta.')).toBeVisible()
    expect(screen.queryByRole('button', { name: 'Suspender conta' })).toBeNull()
    expect(screen.getByText('Nenhum evento de assinatura ou pagamento.')).toBeVisible()
  })
})
