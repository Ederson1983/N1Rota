import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { linkFromLatestEmail } from '../e2e/mailbox'
import { expectNoHorizontalScroll, openModule, signOut, uniqueEmail } from '../e2e/helpers'

/**
 * Jornada comercial completa em localhost, com pagamento SIMULADO:
 * anúncio (link com UTMs) → nissitec/n1rota → página de vendas → "Começar
 * agora" → identificação → checkout simulado → webhook → e-mail de ativação
 * (Mailpit) → senha → perfil → Dashboard → módulos → assinatura ativa;
 * depois o painel Nissitech mostra a aquisição atribuída à campanha.
 */

const SITE = process.env.NISSITECH_SITE_URL ?? 'http://localhost:4321'
const APP = 'http://localhost:5173'
const PASSWORD = 'contaFicticia2026'
const CAMPAIGN = `fluxo-local-${Date.now()}`
const backend = path.resolve(import.meta.dirname, '../../backend')

test('do anúncio até o Dashboard do N1Rota, com pagamento simulado', async ({ page }) => {
  const email = uniqueEmail('fluxo.local')

  // Anúncio → atalho de campanha → página canônica, preservando as UTMs.
  await page.goto(
    `${SITE}/n1rota/?utm_source=instagram&utm_medium=paid_social&utm_campaign=${CAMPAIGN}`,
  )
  await expect(page).toHaveURL(
    `${SITE}/produtos/n1rota/?utm_source=instagram&utm_medium=paid_social&utm_campaign=${CAMPAIGN}`,
  )
  await expect(page.getByRole('heading', { level: 1 })).toContainText('motorista de aplicativo')
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow')
  await page.getByRole('button', { name: 'Recusar opcionais' }).click()
  await expectNoHorizontalScroll(page)

  await page.getByRole('link', { name: 'Começar agora' }).first().click()
  await expect(page).toHaveURL(new RegExp(`^${APP}/contratar\\?.*utm_campaign=${CAMPAIGN}`))
  await page.getByRole('button', { name: 'Recusar opcionais' }).click()
  await page.getByLabel('Seu nome').fill('Conta Fictícia de Teste')
  await page.getByLabel('E-mail').fill(email)
  await page.getByRole('button', { name: 'Continuar para o pagamento' }).click()

  await expect(page.getByText('PROVEDOR DE PAGAMENTO SIMULADO')).toBeVisible()
  await page.getByRole('button', { name: 'Aprovar pagamento' }).click()
  await expect(page.getByRole('heading', { name: 'Pagamento confirmado!' })).toBeVisible()

  await page.goto(await linkFromLatestEmail(email, 'Ative sua conta do N1Rota'))
  await page.getByLabel('Nova senha').fill(PASSWORD)
  await page.getByLabel('Confirme a senha').fill(PASSWORD)
  await page.getByRole('button', { name: 'Ativar e entrar' }).click()
  await page.getByRole('radio', { name: /Carro próprio/ }).check()
  await page.getByRole('button', { name: 'Ir para o Dashboard' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()

  for (const module of [
    'Ganhos',
    'Meta do Dia',
    'Custos operacionais',
    'Despesas pessoais',
    'Relatórios',
  ]) {
    await openModule(
      page,
      module,
      module === 'Relatórios'
        ? 'Relatório mensal'
        : module === 'Meta do Dia'
          ? 'Minha Meta de Hoje'
          : module,
    )
  }
  await openModule(page, 'Assinatura')
  await expect(page.getByText(/Plano de teste \(simulado\)/).first()).toBeVisible()
  await expectNoHorizontalScroll(page)

  await signOut(page)
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
  await signOut(page)
})

test('painel Nissitech local mostra a aquisição atribuída à campanha', async ({ page }) => {
  const adminEmail = uniqueEmail('admin.local')
  const output = execFileSync(
    'php',
    ['artisan', 'n1rota:admin:create', adminEmail, 'Equipe Local', '--role=viewer'],
    {
      cwd: backend,
      env: { ...process.env, PHP_INI_SCAN_DIR: path.resolve(backend, '../infra/php') },
      encoding: 'utf8',
    },
  )
  const password = /Senha \(exibida uma única vez\): (\S+)/.exec(output)?.[1] ?? ''

  await page.goto('/admin')
  await page.getByLabel('E-mail').fill(adminEmail)
  await page.getByLabel('Senha').fill(password)
  await page.getByRole('button', { name: 'Entrar no painel' }).click()
  await expect(page.getByRole('heading', { name: 'Contas' })).toBeVisible()

  const nav = page.getByRole('navigation', { name: 'Painel' })
  await nav.getByRole('link', { name: 'Aquisição' }).click()
  await expect(page.getByRole('heading', { name: 'Aquisição' })).toBeVisible()
  await page.getByRole('button', { name: 'Testes (simulados)' }).click()
  await expect(page.getByText('Exibindo contratações de TESTE')).toBeVisible()
  await expect(page.getByRole('cell', { name: CAMPAIGN, exact: true })).toBeVisible()
  await expectNoHorizontalScroll(page)

  await nav.getByRole('link', { name: 'Cobrança' }).click()
  await expect(page.getByRole('heading', { name: 'Cobrança' })).toBeVisible()
  await nav.getByRole('link', { name: 'Auditoria' }).click()
  await expect(page.getByRole('cell', { name: 'Login no painel' }).first()).toBeVisible()
  await page.getByRole('button', { name: 'Sair' }).click()
  await expect(page.getByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
})
