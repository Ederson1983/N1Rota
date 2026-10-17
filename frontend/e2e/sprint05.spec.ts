import { execFileSync } from 'node:child_process'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { backendEnv } from './environment'
import {
  PASSWORD,
  evidence,
  expectNoHorizontalScroll,
  openModule,
  register,
  signOut,
  uniqueEmail,
} from './helpers'
import { linkFromLatestEmail } from './mailbox'

/**
 * Sprint 05 — direitos do titular (cópia dos dados e exclusão) e painel
 * Nissitech, contra a pilha real.
 */

test('motorista baixa a cópia dos dados e exclui a conta com confirmação por e-mail', async ({
  page,
}) => {
  const email = uniqueEmail('lara')
  await register(page, 'Lara Motorista', email, 'Carro próprio')

  await openModule(page, 'Meu perfil')
  const privacy = page.getByRole('region', { name: 'Privacidade e dados' })
  // Sem botão de JSON: a cópia legível é um PDF gerado no servidor.
  await expect(privacy.getByRole('button', { name: /JSON|Exportar meus dados/ })).toHaveCount(0)
  const download = page.waitForEvent('download')
  await privacy.getByRole('button', { name: 'Baixar cópia dos meus dados' }).click()
  const copy = await download
  expect(copy.suggestedFilename()).toMatch(/^n1rota-copia-dos-meus-dados-.*\.pdf$/)
  expect((await readFile(await copy.path())).subarray(0, 5).toString()).toBe('%PDF-')

  await privacy.getByRole('button', { name: 'Excluir minha conta' }).click()
  await privacy.getByLabel('Confirme com a sua senha', { exact: true }).fill(PASSWORD)
  await expectNoHorizontalScroll(page)
  await evidence(page, '24-privacidade')
  await privacy.getByRole('button', { name: 'Enviar link de confirmação' }).click()
  await expect(privacy.getByText('Aguardando a sua confirmação')).toBeVisible()

  await page.goto(await linkFromLatestEmail(email, 'Confirme a exclusão da sua conta no N1Rota'))
  await page.getByRole('button', { name: 'Confirmar exclusão da conta' }).click()
  await expect(page.getByText('Exclusão confirmada', { exact: true })).toBeVisible()

  await page.goto('/entrar')
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByText('E-mail ou senha incorretos.')).toBeVisible()
})

test('equipe Nissitech consulta contas no painel e a consulta é auditada', async ({ page }) => {
  const driverEmail = uniqueEmail('caio')
  await register(page, 'Caio Motorista', driverEmail, 'Carro alugado')
  await signOut(page)

  const adminEmail = uniqueEmail('admin')
  const output = execFileSync(
    'php',
    ['artisan', 'n1rota:admin:create', adminEmail, 'Equipe E2E', '--role=manager'],
    {
      cwd: path.resolve(import.meta.dirname, '../../backend'),
      env: backendEnv(),
      encoding: 'utf8',
    },
  )
  const adminPassword = /Senha \(exibida uma única vez\): (\S+)/.exec(output)?.[1] ?? ''
  expect(adminPassword.length).toBeGreaterThanOrEqual(24)

  await page.goto('/admin')
  await expect(page.getByRole('heading', { name: 'Painel Nissitech' })).toBeVisible()
  await page.getByLabel('E-mail').fill(adminEmail)
  await page.getByLabel('Senha', { exact: true }).fill(adminPassword)
  await page.getByRole('button', { name: 'Entrar no painel' }).click()
  await expect(page.getByRole('heading', { name: 'Visão geral' })).toBeVisible()

  await page
    .getByRole('navigation', { name: 'Painel' })
    .getByRole('link', { name: 'Clientes' })
    .click()
  await page.getByLabel('Nome ou e-mail').fill(driverEmail)
  await page.getByRole('button', { name: 'Buscar' }).click()
  await expect(page.getByText('1 cliente(s)')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '25-painel-contas')

  await page.getByRole('link', { name: 'Caio Motorista' }).click()
  await expect(page.getByText(driverEmail)).toBeVisible()
  await expect(page.getByRole('button', { name: 'Suspender conta' })).toBeVisible()
  await evidence(page, '26-painel-conta')

  await page
    .getByRole('navigation', { name: 'Painel' })
    .getByRole('link', { name: 'Auditoria' })
    .click()
  await expect(page.getByRole('cell', { name: 'Consulta de cliente' }).first()).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Login no painel' }).first()).toBeVisible()
  await expectNoHorizontalScroll(page)
})
