import AxeBuilder from '../../../Nissitech-Site/node_modules/@axe-core/playwright/dist/index.mjs'
import { test, expect, SITE, PUBLIC_APP, INTENT, DRIVER_KEY } from './fixture'
import type { Locator, Page } from '@playwright/test'

async function noOverflow(page: Page) {
  expect(
    await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    ),
  ).toBe(0)
}

async function touchTarget(locator: Locator) {
  const box = await locator.boundingBox()
  expect(box?.width).toBeGreaterThanOrEqual(44)
  expect(box?.height).toBeGreaterThanOrEqual(44)
}

async function accessible(page: Page) {
  const results = await new AxeBuilder({ page })
    .withTags(['wcag2a', 'wcag2aa', 'wcag21aa'])
    .analyze()
  expect(
    results.violations.map((v) => ({ id: v.id, targets: v.nodes.map((n) => n.target) })),
  ).toEqual([])
}

test('site: acesso sempre visível, menu e jornadas de entrada', async ({ page }, info) => {
  const errors: string[] = []
  page.on('pageerror', (error) => errors.push(error.message))
  for (const path of [
    '/',
    '/produtos/',
    '/produtos/n1rota/',
    '/solucoes/',
    '/contato/',
    '/termos-de-uso/',
  ]) {
    await page.goto(SITE + path)
    const reject = page.getByRole('button', { name: 'Recusar opcionais' })
    if (await reject.isVisible()) await reject.click()
    await noOverflow(page)
    const links = page.locator('#menu-principal ul a')
    await expect(links).toHaveText(['Início', 'Soluções', 'Produtos', 'Contato'])
    if (['/', '/produtos/', '/produtos/n1rota/'].includes(path)) {
      const login = page.locator('header a.product-access')
      await expect(login).toHaveText('Entrar no N1Rota')
      await expect(login).toHaveAttribute('href', PUBLIC_APP + '/entrar')
      await touchTarget(login)
      const geometry = await login.evaluate((element) => {
        const r = element.getBoundingClientRect()
        return {
          top: r.top,
          bottom: r.bottom,
          right: r.right,
          viewport: innerWidth,
          hit: element.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2)),
        }
      })
      expect(geometry.top).toBeGreaterThanOrEqual(0)
      expect(geometry.bottom).toBeLessThan(200)
      expect(geometry.right).toBeLessThanOrEqual(geometry.viewport)
      expect(geometry.hit, 'o botão de login não está coberto').toBe(true)
      await expect(page.locator('main')).toContainText('R$ 29,90/mês')
      await expect(page.locator('main')).not.toContainText(
        /acesso gratuit|assinatura.{0,20}futura/i,
      )
      if (path === '/produtos/n1rota/') {
        await accessible(page)
        await page.screenshot({ path: info.outputPath('site-header.png') })
        const toggle = page.getByRole('button', { name: 'Abrir menu' })
        if (await toggle.isVisible()) {
          await touchTarget(toggle)
          await toggle.tap()
          await expect(
            page.getByRole('navigation', { name: 'Principal', exact: true }),
          ).toBeVisible()
          await expect(login).toBeVisible()
          await page.keyboard.press('Escape')
          await expect(toggle).toBeFocused()
          await toggle.tap()
          await page
            .getByRole('navigation', { name: 'Principal', exact: true })
            .getByRole('link', { name: 'Contato', exact: true })
            .tap()
          await expect(page).toHaveURL(SITE + '/contato/')
        }
      }
    } else await expect(page.locator('header a.product-access')).toHaveCount(0)
  }
  await page.goto(SITE + '/')
  await page.getByRole('link', { name: 'Conhecer o N1Rota', exact: true }).tap()
  await expect(page).toHaveURL(SITE + '/produtos/n1rota/')
  await page.locator('header a.product-access').tap()
  await expect(page).toHaveURL(PUBLIC_APP + '/entrar')
  await expect(page.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
  await page.goto(SITE + '/produtos/')
  await page.getByRole('link', { name: 'Conhecer o N1Rota', exact: true }).tap()
  await page.locator('#cta-hero').tap()
  await expect(page).toHaveURL(PUBLIC_APP + '/cadastro')
  await expect(page.getByRole('heading', { name: 'Bem-vindo ao N1Rota' })).toBeVisible()
  expect(errors).toEqual([])
})

test('login: simplificação, teclado, autofill emulado, erro e recuperação', async ({
  page,
  mock,
}, info) => {
  await page.goto('/entrar')
  await expect(page.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
  await expect(
    page.getByText('Controle financeiro feito para motoristas de aplicativo.'),
  ).toHaveCount(0)
  await expect(page.getByText(/Guarda só o seu e-mail/)).toHaveCount(0)
  await expect(page.getByText('A sessão encerra após 30 minutos de inatividade.')).toBeVisible()
  expect(await page.locator('input:not([type="checkbox"])').count()).toBe(2)
  const email = page.getByLabel('E-mail', { exact: true })
  const password = page.getByLabel('Senha', { exact: true })
  await expect(email).toHaveAttribute('autocomplete', 'username')
  await expect(password).toHaveAttribute('autocomplete', 'current-password')
  for (const field of [email, password]) {
    expect(
      await field.evaluate((e) => parseFloat(getComputedStyle(e).fontSize)),
    ).toBeGreaterThanOrEqual(16)
    await touchTarget(field)
  }
  await email.fill('motorista@example.test')
  await password.fill('SenhaLocal2026!')
  await email.focus()
  await page.keyboard.press('Tab')
  await expect(password).toBeFocused()
  await page.keyboard.press('Tab')
  const show = page.getByRole('button', { name: 'Mostrar senha', exact: true })
  await expect(show).toBeFocused()
  await touchTarget(show)
  await page.keyboard.press('Space')
  await expect(password).toHaveAttribute('type', 'text')
  await expect(password).toHaveValue('SenhaLocal2026!')
  await page.getByRole('button', { name: 'Ocultar senha', exact: true }).tap()
  await expect(password).toHaveAttribute('type', 'password')
  const remember = page.getByRole('checkbox', { name: 'Lembrar meu e-mail', exact: true })
  await expect(remember).not.toBeChecked()
  await touchTarget(page.locator('label').filter({ hasText: 'Lembrar meu e-mail' }))
  await remember.check()
  await page.getByRole('button', { name: 'Entrar', exact: true }).tap()
  await expect(page.getByRole('alert')).toContainText('E-mail ou senha incorretos.')
  await expect(email).toHaveValue('motorista@example.test')
  await expect(password).toHaveValue('SenhaLocal2026!')
  expect(await page.evaluate((key) => localStorage.getItem(key), DRIVER_KEY)).toBeNull()

  // Evento nativo de input: aproxima o preenchimento automático sem usar credenciais reais.
  await email.evaluate((element) => {
    const setValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value')?.set
    if (!setValue) throw new Error('Setter nativo de input indisponível')
    setValue.call(element, 'autofill@example.test')
    element.dispatchEvent(new Event('input', { bubbles: true }))
  })
  await page.getByRole('button', { name: 'Entrar', exact: true }).tap()
  await expect.poll(() => mock.login?.email).toBe('autofill@example.test')
  await noOverflow(page)
  await accessible(page)
  await page.screenshot({ path: info.outputPath('login.png'), fullPage: true })
  await touchTarget(page.getByRole('link', { name: 'Esqueci minha senha' }))
  await page.getByRole('link', { name: 'Esqueci minha senha' }).tap()
  await expect(page.getByRole('heading', { name: 'Recuperar senha' })).toBeVisible()
  await page.getByRole('link', { name: 'Voltar para o login' }).tap()
  await page.getByRole('link', { name: 'Criar conta' }).tap()
  await expect(page.getByRole('button', { name: 'Começar', exact: true })).toBeVisible()
})

test('cadastro: campos, documentos em nova aba e contratação isolada', async ({
  page,
  context,
  mock,
}, info) => {
  await page.goto('/cadastro')
  await expect(page.getByRole('heading', { name: 'Bem-vindo ao N1Rota' })).toBeVisible()
  const start = page.getByRole('button', { name: 'Começar', exact: true })
  await expect(start.locator('svg')).toHaveCount(0)
  await page.getByLabel('Seu nome', { exact: true }).fill('Motorista de Teste')
  await page.getByLabel('E-mail', { exact: true }).fill('motorista@example.test')
  await page.getByLabel('Telefone/WhatsApp (opcional)', { exact: true }).fill('(11) 91234-5678')
  await page.getByLabel('Senha', { exact: true }).fill('SenhaLocal2026!')
  await page.getByLabel('Confirme a senha', { exact: true }).fill('SenhaLocal2026!')
  await expect(page.getByLabel('Telefone/WhatsApp (opcional)', { exact: true })).toHaveAttribute(
    'inputmode',
    'tel',
  )
  await expect(page.getByLabel('E-mail', { exact: true })).toHaveAttribute('inputmode', 'email')
  await page.getByRole('radio', { name: /alugado/i }).check()
  for (const name of ['Termos de Uso', 'Contrato de Assinatura', 'Política de Privacidade']) {
    const link = page.getByRole('link', { name, exact: true })
    await touchTarget(link)
    await expect(link).toHaveAttribute('target', '_blank')
    const opened = context.waitForEvent('page')
    await link.tap()
    const popup = await opened
    await popup.getByRole('heading', { name, exact: true }).waitFor()
    await expect(popup.getByText(/Conteúdo sintético de teste/)).toBeVisible()
    await popup.close()
    await expect(page.getByLabel('Seu nome', { exact: true })).toHaveValue('Motorista de Teste')
    await expect(page.getByLabel('Senha', { exact: true })).toHaveValue('SenhaLocal2026!')
    await expect(page.getByRole('radio', { name: /alugado/i })).toBeChecked()
  }
  await noOverflow(page)
  await accessible(page)
  await page.screenshot({ path: info.outputPath('cadastro.png'), fullPage: true })
  await start.tap()
  await expect(page).toHaveURL(new RegExp(`/contratar/${INTENT}$`))
  await expect(page.getByRole('heading', { name: 'Falta o pagamento' })).toBeVisible()
  expect(mock.registration).toMatchObject({
    name: 'Motorista de Teste',
    email: 'motorista@example.test',
    phone: '(11) 91234-5678',
    profile_type: 'renter',
  })
  await expect(page.getByText(/29,90/).first()).toBeVisible()
})

test('lembrar somente e-mail, reabertura, limpeza e sessão expirada', async ({
  page,
  context,
  mock,
}) => {
  mock.acceptLogin = true
  await page.goto('/entrar')
  await page.getByLabel('E-mail', { exact: true }).fill('motorista@example.test')
  await page.getByLabel('Senha', { exact: true }).fill('SenhaLocal2026!')
  await page.getByRole('checkbox', { name: 'Lembrar meu e-mail', exact: true }).check()
  await page.getByRole('button', { name: 'Entrar', exact: true }).tap()
  await expect(page.getByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()
  const stored = await page.evaluate(() => ({ ...localStorage }))
  expect(JSON.parse(stored[DRIVER_KEY])).toEqual({ email: 'motorista@example.test' })
  expect(JSON.stringify(stored)).not.toMatch(/SenhaLocal2026|password|token/i)
  mock.signedIn = false
  const reopened = await context.newPage()
  await reopened.goto('http://127.0.0.1:4184/entrar')
  await expect(reopened.getByLabel('E-mail', { exact: true })).toHaveValue('motorista@example.test')
  await expect(reopened.getByLabel('Senha', { exact: true })).toHaveValue('')
  await reopened.getByRole('checkbox', { name: 'Lembrar meu e-mail', exact: true }).uncheck()
  expect(await reopened.evaluate((key) => localStorage.getItem(key), DRIVER_KEY)).toBeNull()
  await reopened.reload()
  await expect(reopened.getByLabel('E-mail', { exact: true })).toHaveValue('')
  await reopened.getByLabel('E-mail', { exact: true }).fill('motorista@example.test')
  await reopened.getByLabel('Senha', { exact: true }).fill('SenhaLocal2026!')
  await reopened.getByRole('button', { name: 'Entrar', exact: true }).tap()
  await expect(reopened.getByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()
  expect(await reopened.evaluate((key) => localStorage.getItem(key), DRIVER_KEY)).toBeNull()
  await reopened.evaluate(() => {
    localStorage.clear()
    sessionStorage.clear()
  })
  await context.clearCookies()
  mock.signedIn = false
  mock.expired = true
  await reopened.goto('http://127.0.0.1:4184/ganhos')
  await expect(reopened.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
  await expect(
    reopened.getByText('Sua sessão terminou após 30 minutos sem uso. Entre novamente.'),
  ).toBeVisible()
  await expect(reopened.getByRole('checkbox', { name: 'Lembrar meu e-mail' })).not.toBeChecked()
  await reopened.close()
})

test('reflow, janela reduzida como teclado, orientação e painel administrativo', async ({
  page,
}, info) => {
  const original = page.viewportSize()
  if (!original) throw new Error('Viewport de teste não configurada')
  for (const path of ['/entrar', '/cadastro', '/admin']) {
    await page.goto(path)
    await page.getByRole('heading', { level: 1 }).waitFor()
    if (path === '/admin') {
      await expect(page.getByText('Acesso restrito à equipe Nissitech.')).toBeVisible()
      await expect(
        page.getByRole('checkbox', { name: 'Lembrar meus dados neste dispositivo' }),
      ).toBeVisible()
      await expect(page.getByText(/Guarda só o seu e-mail neste navegador/)).toBeVisible()
      await accessible(page)
      await page.screenshot({ path: info.outputPath('admin.png'), fullPage: true })
      await page.getByLabel('E-mail', { exact: true }).fill('equipe@example.test')
      await page.getByLabel('Senha', { exact: true }).fill('SenhaLocal2026!')
      await page.getByRole('button', { name: 'Entrar no painel' }).tap()
      await expect(page.getByRole('alert')).toContainText('E-mail ou senha incorretos.')
      await expect(page.getByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
    }
    await page.addStyleTag({ content: 'html { font-size: 200% !important; }' })
    await noOverflow(page)
    await page.locator('button[type="submit"]').scrollIntoViewIfNeeded()
    await expect(page.locator('button[type="submit"]')).toBeInViewport()
    await page.reload()
    await page.getByRole('heading', { level: 1 }).waitFor()
    // Emula perda de altura útil; não representa um teclado físico de Android/iOS.
    await page.setViewportSize({ width: original.width, height: 320 })
    const field = page.getByLabel(path === '/cadastro' ? 'Confirme a senha' : 'Senha', {
      exact: true,
    })
    await field.fill('SenhaLocal2026!')
    await field.focus()
    await field.scrollIntoViewIfNeeded()
    await expect(field).toBeFocused()
    await expect(field).toBeInViewport()
    await page.locator('button[type="submit"]').scrollIntoViewIfNeeded()
    await expect(page.locator('button[type="submit"]')).toBeInViewport()
    await noOverflow(page)
    await page.setViewportSize({
      width: Math.max(original.height, original.width),
      height: Math.min(390, original.width),
    })
    await noOverflow(page)
    await expect(page.locator('button[type="submit"]')).toBeVisible()
    await page.setViewportSize(original)
  }
  await page.goto(SITE + '/produtos/n1rota/')
  const reject = page.getByRole('button', { name: 'Recusar opcionais' })
  if (await reject.isVisible()) await reject.click()
  await page.addStyleTag({ content: 'html { font-size: 200% !important; }' })
  await noOverflow(page)
  await expect(page.locator('header a.product-access')).toBeInViewport()
  const cdp = await page.context().newCDPSession(page)
  await cdp.send('Emulation.setPageScaleFactor', { pageScaleFactor: 2 })
  expect(await page.evaluate(() => visualViewport?.scale)).toBe(2)
  await page.locator('header a.product-access').scrollIntoViewIfNeeded()
  await expect(page.locator('header a.product-access')).toBeVisible()
  await cdp.send('Emulation.setPageScaleFactor', { pageScaleFactor: 1 })
})
