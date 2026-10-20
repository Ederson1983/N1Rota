import { act, render, screen } from '@testing-library/react'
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
  it('login informa a política de 30 minutos, envia só e-mail e senha e mostra o rodapé legal', async () => {
    const calls = mockApi((method, url) =>
      method === 'POST' && url.endsWith('/auth/login')
        ? json(422, {
            error: {
              code: 'validation_failed',
              message: 'Dados inválidos.',
              correlation_id: 'c',
              fields: { email: ['E-mail ou senha incorretos.'] },
            },
          })
        : undefined,
    )
    renderAt('/entrar')
    const user = userEvent.setup()

    const email = await screen.findByLabelText('E-mail')
    expect(email).toHaveAttribute('autocomplete', 'username')
    expect(email).toHaveAttribute('name', 'email')
    expect(screen.getByLabelText('Senha')).toHaveAttribute('autocomplete', 'current-password')
    // Só a opção de lembrar o e-mail; nunca "manter conectado" (sessão de 30 min).
    expect(screen.getByRole('checkbox', { name: 'Lembrar meu e-mail' })).not.toBeChecked()
    expect(screen.queryByRole('checkbox', { name: /Manter conectado/ })).toBeNull()
    expect(screen.getByText('A sessão encerra após 30 minutos de inatividade.')).toBeVisible()
    expect(
      screen.queryByText('Controle financeiro feito para motoristas de aplicativo.'),
    ).toBeNull()
    expect(screen.queryByText(/Guarda só o seu e-mail/)).toBeNull()
    expect(screen.queryByText(/O navegador pode guardar/)).toBeNull()
    expect(screen.getAllByRole('textbox')).toHaveLength(1)
    expect(screen.getByRole('link', { name: 'Esqueci minha senha' })).toHaveAttribute(
      'href',
      '/esqueci-senha',
    )
    expect(screen.getByRole('link', { name: 'Criar conta' })).toHaveAttribute('href', '/cadastro')

    await user.type(email, 'ana@example.com')
    await user.type(screen.getByLabelText('Senha'), 'abcdef12')
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByText('E-mail ou senha incorretos.')).toBeVisible()
    const login = calls.find((call) => call.url.endsWith('/auth/login'))
    expect(login?.body).toEqual({ email: 'ana@example.com', password: 'abcdef12' })
    expect(
      screen.getByText(/© \d{4} Nissitech Soluções em Software\. Todos os direitos reservados\./),
    ).toBeVisible()
    expect(screen.queryByText('®')).toBeNull()
  })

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

    expect(await screen.findByText(/Novo envio solicitado/)).toBeVisible()
    expect(calls.some((call) => call.url.endsWith('/verification-notification'))).toBe(true)
  })

  it('saída em outra aba encerra a sessão aqui sem chamar a API', async () => {
    const calls = mockApi((_method, url) => {
      if (url === '/api/v1/me') return json(200, { data: USER })
      if (url === '/api/v1/tenant-context') {
        return json(403, {
          error: { code: 'email_not_verified', message: 'Confirme.', correlation_id: 'c' },
        })
      }
    })
    renderAt('/')
    expect(await screen.findByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()
    // Aguarda os efeitos da sessão antes de simular o evento de outra aba.
    await act(async () => Promise.resolve())
    const before = calls.length

    await act(async () => {
      window.dispatchEvent(
        new StorageEvent('storage', {
          key: 'n1rota:auth-event',
          newValue: JSON.stringify({ type: 'ended', at: Date.now() }),
        }),
      )
    })

    expect(await screen.findByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
    expect(screen.getByText('Sua sessão terminou. Entre novamente para continuar.')).toBeVisible()
    expect(calls.length).toBe(before)
  })

  it('expiração por inatividade volta ao login com o aviso do servidor', async () => {
    let expired = false
    mockApi((_method, url) => {
      if (url === '/api/v1/me' && !expired) return json(200, { data: USER })
      if (url === '/api/v1/tenant-context') {
        return json(403, {
          error: { code: 'email_not_verified', message: 'Confirme.', correlation_id: 'c' },
        })
      }
      if (url === '/api/v1/me') {
        return json(401, {
          error: {
            code: 'session_expired',
            message: 'Sua sessão terminou após 30 minutos sem uso. Entre novamente.',
            correlation_id: 'c',
          },
        })
      }
    })
    renderAt('/')
    expect(await screen.findByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()

    expired = true
    await userEvent.click(screen.getByRole('button', { name: 'Já confirmei' }))

    expect(
      await screen.findByText('Sua sessão terminou após 30 minutos sem uso. Entre novamente.'),
    ).toBeVisible()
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
