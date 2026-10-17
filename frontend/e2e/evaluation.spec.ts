import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { backendEnv } from './environment'
import { evidence, expectNoHorizontalScroll, isMobile, register, uniqueEmail } from './helpers'

/**
 * Programa de Avaliação de ponta a ponta, contra a pilha real: conta real
 * cadastrada e confirmada, concessão pelo painel, uso e avaliação pelo
 * participante, leitura da avaliação pela equipe. Sem cobrança.
 */

const BACKEND = path.resolve(import.meta.dirname, '../../backend')

function artisan(...args: string[]): string {
  return execFileSync('php', ['artisan', ...args], {
    cwd: BACKEND,
    env: backendEnv(),
    encoding: 'utf8',
  })
}

test('equipe concede 15 dias de avaliação e lê a avaliação do participante', async ({
  page,
  browser,
}) => {
  const driverEmail = uniqueEmail('avaliador')
  const driverName = `Rui Avaliador ${test.info().project.name}`
  const suggestion = `Exportar os ganhos para planilha (${driverEmail}).`
  await register(page, driverName, driverEmail, 'Carro próprio')

  // Painel em outro contexto (outra sessão), como outra pessoa em outro computador.
  const adminContext = await browser.newContext({ baseURL: test.info().project.use.baseURL })
  const admin = await adminContext.newPage()
  const adminEmail = uniqueEmail('painel-avaliacao')
  const output = artisan('n1rota:admin:create', adminEmail, 'Equipe E2E', '--role=manager')
  const password = /Senha \(exibida uma única vez\): (\S+)/.exec(output)?.[1] ?? ''
  await admin.goto('/admin')
  await admin.getByLabel('E-mail').fill(adminEmail)
  await admin.getByLabel('Senha', { exact: true }).fill(password)
  await admin.getByRole('button', { name: 'Entrar no painel' }).click()
  await expect(admin.getByRole('heading', { name: 'Visão geral' })).toBeVisible()
  await admin.goto('/admin/avaliacao')
  await expect(
    admin.getByRole('heading', { name: 'Programa de Avaliação', level: 1 }),
  ).toBeVisible()

  await admin.getByLabel('E-mail usado no cadastro').fill(driverEmail)
  await admin.getByRole('button', { name: 'Localizar' }).click()
  await expect(admin.getByRole('definition').filter({ hasText: driverName })).toBeVisible()
  await admin.getByLabel('Duração').selectOption('15')
  await admin.getByRole('button', { name: 'Conceder acesso de avaliação' }).click()
  await admin.getByRole('dialog').getByRole('button', { name: 'Conceder' }).click()
  await expect(admin.getByText(/Acesso de avaliação liberado por 15 dias/)).toBeVisible()
  await expectNoHorizontalScroll(admin)
  await evidence(admin, '40-painel-programa-avaliacao')

  // Participante: indicação discreta e área de avaliação.
  await page.reload()
  if (!isMobile()) {
    await expect(page.getByRole('link', { name: /Programa de Avaliação/ })).toContainText('15 dias')
  }
  await page.goto('/avaliar')
  await expect(page.getByText(/15 dias restantes/)).toBeVisible()
  // Clica na estrela visível (o radio fica oculto visualmente, acessível ao leitor de tela).
  const star = (label: string) => page.locator('label').filter({ has: page.getByLabel(label) })
  await star('4 de 5 estrelas').first().click()
  await star('5 de 5 estrelas').nth(1).click()
  await page.getByRole('radio', { name: 'Parcialmente' }).check()
  await page.getByPlaceholder('O que poderia melhorar').fill(suggestion)
  await page.getByRole('button', { name: 'Enviar avaliação' }).click()
  await expect(page.getByText('Avaliação registrada. Obrigado!')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Enviar nova versão' })).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '41-avaliar-o-n1rota')

  await admin.reload()
  await expect(admin.getByText(suggestion, { exact: false })).toBeVisible()
  await adminContext.close()
})
