import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AppRoutes } from '../../app/App'
import { ToastProvider } from '../../components/ui/toast/ToastProvider'
import { SessionProvider } from '../session/SessionProvider'

type Handler = (method: string, url: string, body: unknown) => Response | undefined

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const unauthenticated = () =>
  json(401, { error: { code: 'unauthenticated', message: 'Sem sessão.', correlation_id: 'c' } })

/** Rotas não tratadas pelo cenário respondem como visitante sem sessão. */
function mockApi(handler: Handler) {
  const calls: { method: string; url: string; body: unknown }[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      const method = init?.method ?? 'GET'
      const body: unknown = init?.body ? JSON.parse(String(init.body)) : undefined
      calls.push({ method, url, body })
      if (url.startsWith('/sanctum/csrf-cookie')) return Promise.resolve(new Response(null))
      return Promise.resolve(handler(method, url, body) ?? unauthenticated())
    }),
  )
  return calls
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

const USER = { id: 'u1', name: 'Ana', email: 'ana@example.com', email_verified: false }

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('fluxos de autenticação', () => {
  it('conta sem e-mail confirmado vê a tela de confirmação e reenvia o link', async () => {
    const calls = mockApi((method, url) => {
      if (url === '/api/v1/me') return json(200, { data: USER })
      if (url === '/api/v1/tenant-context') {
        return json(403, {
          error: { code: 'email_not_verified', message: 'Confirme.', correlation_id: 'c' },
        })
      }
      if (method === 'POST' && url === '/api/v1/auth/email/verification-notification') {
        return json(202, { data: { email_verified: false } })
      }
    })

    renderAt('/')

    expect(await screen.findByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()
    expect(screen.getByText(/ana@example\.com/)).toBeVisible()

    await userEvent.click(screen.getByRole('button', { name: 'Reenviar e-mail' }))

    expect(await screen.findByText(/Enviamos um novo link/)).toBeVisible()
    expect(calls.some((call) => call.url.endsWith('/verification-notification'))).toBe(true)
  })

  it('recuperação de senha mostra a resposta genérica do servidor', async () => {
    const message = 'Se houver uma conta com este e-mail, enviaremos as instruções.'
    const calls = mockApi((method, url) =>
      method === 'POST' && url === '/api/v1/auth/forgot-password'
        ? json(202, { data: { message } })
        : undefined,
    )

    renderAt('/esqueci-senha')

    await userEvent.type(await screen.findByLabelText('E-mail'), 'quem@example.com')
    await userEvent.click(screen.getByRole('button', { name: 'Enviar link' }))

    expect(await screen.findByText(new RegExp(message))).toBeVisible()
    expect(calls.find((call) => call.url.endsWith('/forgot-password'))?.body).toEqual({
      email: 'quem@example.com',
    })
  })

  it('redefinição envia token e e-mail do link e volta ao login com aviso', async () => {
    const calls = mockApi((method, url) =>
      method === 'POST' && url === '/api/v1/auth/reset-password'
        ? json(200, { data: { message: 'Senha redefinida. Entre com a nova senha.' } })
        : undefined,
    )

    renderAt('/redefinir-senha?token=abc123&email=ana%40example.com')

    await userEvent.type(await screen.findByLabelText('Nova senha'), 'novaSenha2026')
    await userEvent.type(screen.getByLabelText('Confirme a nova senha'), 'novaSenha2026')
    await userEvent.click(screen.getByRole('button', { name: 'Salvar nova senha' }))

    expect(await screen.findByText('Senha redefinida. Entre com a nova senha.')).toBeVisible()
    expect(screen.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
    expect(calls.find((call) => call.url.endsWith('/reset-password'))?.body).toEqual({
      token: 'abc123',
      email: 'ana@example.com',
      password: 'novaSenha2026',
      password_confirmation: 'novaSenha2026',
    })
  })

  it('link de confirmação é enviado uma única vez à API', async () => {
    const calls = mockApi((method, url) =>
      method === 'POST' && url.startsWith('/api/v1/auth/email/verify/')
        ? json(200, { data: { email_verified: true } })
        : undefined,
    )

    renderAt('/verificar-email?id=u1&hash=h1&expires=99&signature=s1')

    expect(await screen.findByText('E-mail confirmado!')).toBeVisible()
    const verifications = calls.filter((call) => call.url.includes('/email/verify/'))
    expect(verifications).toHaveLength(1)
    expect(verifications[0]?.url).toBe('/api/v1/auth/email/verify/u1/h1?expires=99&signature=s1')
  })

  it('link de redefinição incompleto não mostra o formulário', async () => {
    mockApi(() => undefined)

    renderAt('/redefinir-senha')

    expect(await screen.findByText('Link incompleto')).toBeVisible()
    expect(screen.queryByLabelText('Nova senha')).toBeNull()
  })
})
