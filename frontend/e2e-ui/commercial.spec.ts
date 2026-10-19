import { expect, test } from '@playwright/test'

const id = 'A'.repeat(32)
const plan = {
  code: 'mensal',
  name: 'N1Rota Mensal',
  description: null,
  price_amount: '29.90',
  currency: 'BRL',
  billing_interval: 'month',
  is_test: true,
}

test('contratação: cadastro sem sessão, revisão e recuperação antes do login', async ({ page }) => {
  const payments: unknown[] = []
  await page.route('**/sanctum/csrf-cookie', (route) => route.fulfill({ status: 204 }))
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname
    if (path.endsWith('/me'))
      return route.fulfill({
        status: 401,
        json: { error: { code: 'unauthenticated', message: 'Sem sessão.' } },
      })
    let data: unknown = null
    if (path.endsWith('/sales/offer'))
      data = {
        plan,
        provider: 'asaas',
        simulated: true,
        checkout_available: true,
        legal_ready: true,
      }
    if (path.endsWith('/auth/register')) data = { pending_activation: true, checkout_id: id }
    if (path.endsWith(`/sales/intents/${id}`))
      data = {
        id,
        plan,
        provider: 'asaas',
        status: 'identified',
        is_simulated: true,
        commercial_registration: true,
        existing_account: true,
        email_hint: 'c****@e****.com',
        checkout: null,
        expires_at: '2027-01-01T00:00:00Z',
      }
    if (path.endsWith('/checkout')) {
      payments.push(route.request().postDataJSON())
      return route.fulfill({
        status: 502,
        json: {
          error: {
            code: 'provider_error',
            message: 'Comunicação temporariamente indisponível. Retome a mesma contratação.',
          },
        },
      })
    }
    if (path.endsWith('/recover'))
      data = {
        message:
          'Se houver uma contratação pendente, enviaremos as instruções ao e-mail informado.',
      }
    await route.fulfill({ status: path.endsWith('/auth/register') ? 201 : 200, json: { data } })
  })
  await page.goto('/contratar')
  await page.getByRole('button', { name: 'Recusar opcionais' }).click()
  await page.getByRole('button', { name: 'Cadastrar para contratar' }).click()
  await page.getByLabel('Seu nome', { exact: true }).fill('Cliente Local')
  await page.getByLabel('E-mail', { exact: true }).fill('cliente@example.com')
  await page.getByLabel('Senha', { exact: true }).fill('SenhaCliente2026!')
  await page.getByLabel('Confirme a senha', { exact: true }).fill('SenhaCliente2026!')
  await page.getByRole('button', { name: 'Começar →' }).click()
  await expect(page).toHaveURL(new RegExp(`/contratar/${id}$`))
  await expect(page.getByRole('heading', { name: 'Falta o pagamento' })).toBeVisible()
  await expect(page.getByText(/29,90/).first()).toBeVisible()
  await expect(page.getByText(/tolerância de 7 dias/)).toBeVisible()
  const pay = page.getByRole('button', { name: 'Continuar no Asaas' })
  await expect(pay).toBeDisabled()
  await page.getByLabel('CPF ou CNPJ do pagador').fill('52998224725')
  await page.getByLabel('Forma de pagamento').selectOption('pix')
  await expect(page.getByText(/Não é Pix Automático/)).toBeVisible()
  await page.getByRole('checkbox', { name: /Li e aceito/ }).check()
  await pay.click()
  await expect(
    page.getByText('Comunicação temporariamente indisponível. Retome a mesma contratação.'),
  ).toBeVisible()
  expect(payments).toEqual([{ payment_method: 'pix', document: '52998224725', accept_terms: true }])
  await page.getByLabel('E-mail da contratação').fill('cliente@example.com')
  await page.getByRole('button', { name: 'Recuperar contratação por e-mail' }).click()
  await expect(page.getByText(/Se houver uma contratação pendente/)).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  )
  await expect(
    page.getByRole('link', { name: 'Termos de Uso', exact: true }).first(),
  ).toHaveAttribute('href', '/documentos/terms_of_use')
})

test('pagamento confirmado de conta comercial exige link de ativação', async ({ page }) => {
  await page.route('**/api/v1/**', async (route) => {
    const path = new URL(route.request().url()).pathname
    if (path.endsWith('/me'))
      return route.fulfill({
        status: 401,
        json: { error: { code: 'unauthenticated', message: 'Sem sessão.' } },
      })
    await route.fulfill({
      json: {
        data: {
          id,
          plan,
          provider: 'asaas',
          status: 'paid',
          is_simulated: true,
          commercial_registration: true,
          existing_account: true,
          email_hint: 'c****@e****.com',
          checkout: null,
          expires_at: '2027-01-01T00:00:00Z',
        },
      },
    })
  })
  await page.goto(`/contratar/${id}?retorno=sucesso`)
  await expect(page.getByRole('heading', { name: 'Pagamento confirmado!' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Reenviar link de ativação' })).toBeVisible()
  await expect(page.getByRole('button', { name: 'Entrar no N1Rota' })).toHaveCount(0)
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(
    true,
  )
})
