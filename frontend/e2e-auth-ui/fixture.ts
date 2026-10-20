import { expect, test as base, type BrowserContext } from '@playwright/test'

export const SITE = 'http://127.0.0.1:4334'
export const LOCAL_APP = 'http://127.0.0.1:4184'
export const PUBLIC_APP = 'https://n1rota.nissitec.com.br'
export const INTENT = 'A'.repeat(32)
export const DRIVER_KEY = 'n1rota:remember-login:driver'
export const plan = {
  code: 'n1rota-mensal',
  name: 'N1Rota Mensal',
  price_amount: '29.90',
  currency: 'BRL',
  billing_interval: 'month',
  is_test: true,
}
const USER = {
  id: 'local-driver',
  name: 'Motorista Local',
  email: 'motorista@example.test',
  email_verified: false,
}
const documents = [
  { type: 'terms_of_use', title: 'Termos de Uso' },
  { type: 'subscription_contract', title: 'Contrato de Assinatura' },
  { type: 'privacy_policy', title: 'Política de Privacidade' },
].map((doc) => ({
  ...doc,
  type_label: doc.title,
  version: 1,
  effective_from: '2026-10-20',
  body_hash: '0'.repeat(64),
  body: 'Conteúdo sintético de teste de interface. Sem validade jurídica.',
}))

export interface MockState {
  signedIn: boolean
  acceptLogin: boolean
  expired: boolean
  registration: Record<string, unknown> | null
  login: Record<string, unknown> | null
  forbiddenNetwork: string[]
}

async function isolate(context: BrowserContext, state: MockState) {
  await context.route('**/*', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname
    const guest = {
      error: {
        code: state.expired ? 'session_expired' : 'unauthenticated',
        message: state.expired
          ? 'Sua sessão terminou após 30 minutos sem uso. Entre novamente.'
          : 'Sem sessão.',
      },
    }
    if (path === '/sanctum/csrf-cookie') return route.fulfill({ status: 204 })
    if (path.startsWith('/api/')) {
      if (path === '/api/v1/me')
        return route.fulfill({
          status: state.signedIn ? 200 : 401,
          json: state.signedIn ? { data: USER } : guest,
        })
      if (path === '/api/v1/auth/login') {
        state.login = request.postDataJSON()
        if (state.acceptLogin) {
          state.signedIn = true
          return route.fulfill({ json: { data: USER } })
        }
        return route.fulfill({
          status: 422,
          json: {
            error: {
              code: 'validation_failed',
              message: 'Confira os dados.',
              fields: { email: ['E-mail ou senha incorretos.'] },
            },
          },
        })
      }
      if (path === '/api/v1/tenant-context')
        return route.fulfill({
          status: 403,
          json: { error: { code: 'email_not_verified', message: 'Confirme seu e-mail.' } },
        })
      if (path === '/api/v1/auth/register') {
        state.registration = request.postDataJSON()
        return route.fulfill({
          status: 201,
          json: { data: { pending_activation: true, checkout_id: INTENT } },
        })
      }
      if (path === `/api/v1/sales/intents/${INTENT}`)
        return route.fulfill({
          json: {
            data: {
              id: INTENT,
              plan,
              provider: 'asaas',
              status: 'identified',
              is_simulated: true,
              commercial_registration: true,
              existing_account: true,
              email_hint: 'm****@e****.test',
              checkout: null,
              expires_at: '2027-01-01T00:00:00Z',
            },
          },
        })
      if (path === '/api/v1/sales/offer')
        return route.fulfill({
          json: {
            data: {
              plan,
              provider: 'asaas',
              simulated: true,
              checkout_available: true,
              legal_ready: true,
            },
          },
        })
      if (path === '/api/v1/legal/documents') return route.fulfill({ json: { data: documents } })
      if (path.startsWith('/api/v1/legal/documents/'))
        return route.fulfill({
          json: { data: documents.find((doc) => path.endsWith('/' + doc.type)) },
        })
      if (path === '/api/v1/marketing/config')
        return route.fulfill({
          json: {
            data: {
              meta_pixel_id: null,
              google_ads_id: null,
              google_lead_label: null,
              google_checkout_label: null,
            },
          },
        })
      if (path === '/api/v1/admin/me') return route.fulfill({ status: 401, json: guest })
      if (path === '/api/v1/admin/auth/login')
        return route.fulfill({
          status: 422,
          json: {
            error: {
              code: 'validation_failed',
              message: 'E-mail ou senha incorretos.',
              fields: { email: ['E-mail ou senha incorretos.'] },
            },
          },
        })
      // Nenhuma rota da API, inclusive pagamento/e-mail, alcança Laravel ou serviços remotos.
      return route.fulfill({
        status: 404,
        json: {
          error: { code: 'mock_route_missing', message: 'Rota fora do cenário de interface.' },
        },
      })
    }
    if (url.origin === PUBLIC_APP)
      return route.fulfill({ response: await route.fetch({ url: LOCAL_APP + path + url.search }) })
    if ([SITE, LOCAL_APP].includes(url.origin) && request.method() === 'GET')
      return route.continue()
    state.forbiddenNetwork.push(request.url())
    return route.abort('blockedbyclient')
  })
}

export const test = base.extend<{ mock: MockState }>({
  mock: [
    async ({ context }, use) => {
      const state: MockState = {
        signedIn: false,
        acceptLogin: false,
        expired: false,
        registration: null,
        login: null,
        forbiddenNetwork: [],
      }
      await isolate(context, state)
      await use(state)
      await context.unrouteAll({ behavior: 'wait' })
      expect(state.forbiddenNetwork, 'nenhuma requisição externa foi necessária').toEqual([])
    },
    { auto: true },
  ],
})
export { expect }
