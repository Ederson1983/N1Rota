import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AppRoutes } from '../../app/App'
import { ToastProvider } from '../../components/ui/toast/ToastProvider'
import { SessionProvider } from '../session/SessionProvider'

/**
 * "Lembrar meus dados neste dispositivo": só o e-mail, por perfil, depois de
 * um login bem-sucedido; desmarcar apaga; senha e tokens nunca são guardados.
 */

const DRIVER_KEY = 'n1rota:remember-login:driver'
const ADMIN_KEY = 'n1rota:remember-login:admin'
const PASSWORD = 'SenhaSecreta#2026'
const DRIVER_OPTION = /Lembrar meu e-mail/
const ADMIN_OPTION = /Lembrar meus dados neste dispositivo/

function json(status: number, body: unknown): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const unauthenticated = () =>
  json(401, { error: { code: 'unauthenticated', message: 'Sem sessão.', correlation_id: 'c' } })

const USER = { id: 'u1', name: 'Ana', email: 'ana@example.com', email_verified: false }
const ADMIN = {
  id: 'a1',
  name: 'Olga',
  email: 'olga@nissitech.test',
  role: 'owner',
  role_label: 'Proprietário',
  can_manage_accounts: true,
  permissions: [] as string[],
  simulated_by_default: true,
}

function mockApi(options: { loginOk?: boolean } = {}) {
  let driver = false
  let admin = false
  vi.stubGlobal(
    'fetch',
    vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      const method = init?.method ?? 'GET'
      if (url.startsWith('/sanctum/csrf-cookie')) return Promise.resolve(new Response(null))
      if (method === 'POST' && url === '/api/v1/auth/login') {
        if (options.loginOk === false) {
          return Promise.resolve(
            json(422, {
              error: {
                code: 'validation_failed',
                message: 'x',
                correlation_id: 'c',
                fields: { email: ['E-mail ou senha incorretos.'] },
              },
            }),
          )
        }
        driver = true
        return Promise.resolve(json(200, { data: USER }))
      }
      if (url === '/api/v1/me' && driver) return Promise.resolve(json(200, { data: USER }))
      if (url === '/api/v1/tenant-context') {
        return Promise.resolve(
          json(403, { error: { code: 'email_not_verified', message: 'x', correlation_id: 'c' } }),
        )
      }
      if (method === 'POST' && url === '/api/v1/admin/auth/login') {
        admin = true
        return Promise.resolve(json(200, { data: ADMIN }))
      }
      if (url === '/api/v1/admin/me' && admin) return Promise.resolve(json(200, { data: ADMIN }))
      return Promise.resolve(unauthenticated())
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

/** Nenhum armazenamento do navegador contém a senha ou algo parecido com token. */
function expectNoSecretsStored() {
  const everything = [
    ...Object.keys(localStorage).map((key) => `${key}=${localStorage.getItem(key) ?? ''}`),
    ...Object.keys(sessionStorage).map((key) => `${key}=${sessionStorage.getItem(key) ?? ''}`),
    document.cookie,
  ].join('\n')
  expect(everything).not.toContain(PASSWORD)
  expect(everything).not.toMatch(/token|password|senha/i)
}

beforeEach(() => {
  localStorage.clear()
  sessionStorage.clear()
})

afterEach(() => {
  vi.unstubAllGlobals()
})

describe('lembrar meus dados neste dispositivo', () => {
  it('motorista: desmarcada por padrão; marcada guarda só o e-mail após o login', async () => {
    mockApi()
    const user = userEvent.setup()
    renderAt('/entrar')

    const option = await screen.findByRole('checkbox', { name: DRIVER_OPTION })
    expect(option).not.toBeChecked()
    await user.type(screen.getByLabelText('E-mail'), 'Ana@Example.com')
    await user.type(screen.getByLabelText('Senha'), PASSWORD)
    await user.click(option)
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()
    expect(JSON.parse(localStorage.getItem(DRIVER_KEY) ?? '{}')).toEqual({
      email: 'ana@example.com',
    })
    expect(localStorage.getItem(ADMIN_KEY)).toBeNull()
    expectNoSecretsStored()
  })

  it('motorista: e-mail preenchido no próximo acesso; desmarcar remove na hora', async () => {
    localStorage.setItem(DRIVER_KEY, JSON.stringify({ email: 'ana@example.com' }))
    mockApi()
    const user = userEvent.setup()
    renderAt('/entrar')

    const option = await screen.findByRole('checkbox', { name: DRIVER_OPTION })
    expect(option).toBeChecked()
    expect(screen.getByLabelText('E-mail')).toHaveValue('ana@example.com')
    expect(screen.getByLabelText('Senha')).toHaveValue('')
    expect(screen.getByLabelText('Senha')).toHaveAttribute('autocomplete', 'current-password')

    await user.click(option)
    expect(localStorage.getItem(DRIVER_KEY)).toBeNull()
  })

  it('login recusado não guarda nada', async () => {
    mockApi({ loginOk: false })
    const user = userEvent.setup()
    renderAt('/entrar')

    await user.click(await screen.findByRole('checkbox', { name: DRIVER_OPTION }))
    await user.type(screen.getByLabelText('E-mail'), 'errado@example.com')
    await user.type(screen.getByLabelText('Senha'), PASSWORD)
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByText('E-mail ou senha incorretos.')).toBeVisible()
    expect(localStorage.getItem(DRIVER_KEY)).toBeNull()
  })

  it('painel tem preferência própria, independente da do motorista', async () => {
    localStorage.setItem(DRIVER_KEY, JSON.stringify({ email: 'ana@example.com' }))
    mockApi()
    const user = userEvent.setup()
    renderAt('/admin')

    expect(await screen.findByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
    expect(screen.getByText('Acesso restrito à equipe Nissitech.')).toBeVisible()
    expect(screen.getByText(/Guarda só o seu e-mail neste navegador/)).toBeVisible()
    const option = screen.getByRole('checkbox', { name: ADMIN_OPTION })
    expect(option).not.toBeChecked()
    expect(screen.getByLabelText('E-mail')).toHaveValue('')
    expect(screen.getByLabelText('E-mail')).toHaveAttribute('autocomplete', 'username')
    expect(screen.getByLabelText('Senha')).toHaveAttribute('autocomplete', 'current-password')

    await user.type(screen.getByLabelText('E-mail'), 'olga@nissitech.test')
    await user.type(screen.getByLabelText('Senha'), PASSWORD)
    await user.click(option)
    await user.click(screen.getByRole('button', { name: 'Entrar no painel' }))

    await vi.waitFor(() =>
      expect(JSON.parse(localStorage.getItem(ADMIN_KEY) ?? '{}')).toEqual({
        email: 'olga@nissitech.test',
      }),
    )
    expect(JSON.parse(localStorage.getItem(DRIVER_KEY) ?? '{}')).toEqual({
      email: 'ana@example.com',
    })
    expectNoSecretsStored()
  })
})
