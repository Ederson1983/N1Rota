import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { linkFromLatestEmail } from '../e2e/mailbox'
import { expectNoHorizontalScroll, openModule, signOut, uniqueEmail } from '../e2e/helpers'

/**
 * Fluxo comercial completo em localhost: site institucional → página do
 * N1Rota → "Criar conta" → cadastro → confirmação pelo Mailpit → Dashboard →
 * módulos → assinatura → sair → entrar novamente; e o painel Nissitech.
 */

const SITE = process.env.NISSITECH_SITE_URL ?? 'http://localhost:4321'
const PASSWORD = 'contaFicticia2026'
const backend = path.resolve(import.meta.dirname, '../../backend')

test('do site da Nissitech até o Dashboard do N1Rota', async ({ page }) => {
  const email = uniqueEmail('fluxo.local')

  await page.goto(`${SITE}/`)
  await expect(page.getByRole('heading', { level: 1 })).toBeVisible()
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex, nofollow')
  await expectNoHorizontalScroll(page)

  await page.getByRole('link', { name: 'Conhecer o N1Rota' }).click()
  await expect(page).toHaveURL(`${SITE}/produtos/n1rota/`)
  await expect(page.getByRole('heading', { level: 1 })).toContainText('N1Rota')

  // Em desenvolvimento, o botão aponta para o N1Rota local.
  const signUp = page.getByRole('link', { name: 'Criar conta' }).first()
  await expect(signUp).toHaveAttribute('href', 'http://localhost:5173/cadastro')
  await signUp.click()
  await expect(page).toHaveURL('http://localhost:5173/cadastro')

  await page.getByRole('radio', { name: /Carro próprio/ }).check()
  await page.getByLabel('Seu nome').fill('Conta Fictícia de Teste')
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByLabel('Confirme a senha').fill(PASSWORD)
  await page.getByRole('button', { name: 'Começar →' }).click()
  await expect(page.getByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()

  await page.goto(await linkFromLatestEmail(email, 'Confirme seu e-mail no N1Rota'))
  await expect(page.getByText('E-mail confirmado!')).toBeVisible()
  await page.getByRole('link', { name: 'Ir para o N1Rota' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()

  for (const module of [
    'Ganhos',
    'Régua do Dia',
    'Custos operacionais',
    'Despesas pessoais',
    'Relatórios',
  ]) {
    await openModule(page, module, module === 'Relatórios' ? 'Relatório mensal' : module)
  }
  await openModule(page, 'Assinatura')
  await expect(page.getByText('Nenhum plano disponível')).toBeVisible()
  await expectNoHorizontalScroll(page)

  await signOut(page)
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
  await signOut(page)
})

test('painel Nissitech local com administrador fictício', async ({ page }) => {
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
  await page
    .getByRole('navigation', { name: 'Painel' })
    .getByRole('link', { name: 'Cobrança' })
    .click()
  await expect(page.getByRole('heading', { name: 'Cobrança' })).toBeVisible()
  await page
    .getByRole('navigation', { name: 'Painel' })
    .getByRole('link', { name: 'Auditoria' })
    .click()
  await expect(page.getByRole('cell', { name: 'Login no painel' }).first()).toBeVisible()
  await page.getByRole('button', { name: 'Sair' }).click()
  await expect(page.getByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
})
