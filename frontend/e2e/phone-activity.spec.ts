import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { expect, test, type Page } from '@playwright/test'
import { backendEnv } from './environment'
import {
  PASSWORD,
  confirmEmail,
  evidence,
  expectNoHorizontalScroll,
  openModule,
  signOut,
  uniqueEmail,
} from './helpers'

/**
 * Telefone/WhatsApp opcional (cadastro e Meu perfil), indicadores "Ativos
 * agora/hoje" e ficha do cliente com contato e última atividade — no celular
 * e no desktop, sem rolagem horizontal.
 */

const BACKEND = path.resolve(import.meta.dirname, '../../backend')

function artisan(...args: string[]): string {
  return execFileSync('php', ['artisan', ...args], {
    cwd: BACKEND,
    env: backendEnv(),
    encoding: 'utf8',
  })
}

async function loginAsNewAdmin(page: Page) {
  const email = uniqueEmail('painel-contato')
  const output = artisan('n1rota:admin:create', email, 'Equipe E2E', '--role=viewer')
  const password = /Senha \(exibida uma única vez\): (\S+)/.exec(output)?.[1] ?? ''
  expect(password.length).toBeGreaterThanOrEqual(24)

  await page.goto('/admin')
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(password)
  await page.getByRole('button', { name: 'Entrar no painel' }).click()
  await expect(page.getByRole('heading', { name: 'Visão geral' })).toBeVisible()
}

test('telefone no cadastro e no perfil; painel mostra contato, atividade e ativos', async ({
  page,
}) => {
  const email = uniqueEmail('telefone')

  // Cadastro com telefone opcional (celular digitado livremente).
  await page.goto('/cadastro')
  await page.getByRole('radio', { name: /Carro próprio/ }).check()
  await page.getByLabel('Seu nome').fill('Rita Telefone')
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Telefone/WhatsApp (opcional)').fill('11 91234-5678')
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByLabel('Confirme a senha', { exact: true }).fill(PASSWORD)
  await expectNoHorizontalScroll(page)
  await evidence(page, 'telefone-cadastro')
  await page.getByRole('button', { name: 'Começar →' }).click()
  await confirmEmail(page, email)

  // Meu perfil: telefone normalizado e exibido no formato brasileiro.
  await openModule(page, 'Meu perfil')
  const phone = page.getByLabel('Telefone/WhatsApp (opcional)')
  await expect(phone).toHaveValue('(11) 91234-5678')
  await phone.fill('(11) 9999')
  await page.getByRole('button', { name: 'Salvar dados' }).click()
  await expect(page.getByText(/Informe um telefone brasileiro com DDD/)).toBeVisible()
  await phone.fill('(21) 99876-5432')
  await page.getByRole('button', { name: 'Salvar dados' }).click()
  await expect(page.getByText('Dados salvos!')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, 'telefone-perfil')
  await signOut(page)

  // Painel: o motorista acabou de usar o app → conta em "Ativos agora" e "Ativos hoje".
  await loginAsNewAdmin(page)
  await expect(page.getByText('Ativos agora')).toBeVisible()
  await expect(page.getByText('uso nos últimos 5 min (não é presença em tempo real)')).toBeVisible()
  await expect(page.getByText('Ativos hoje')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, 'telefone-visao-geral')

  await page.goto('/admin/clientes')
  await page.getByLabel('Nome ou e-mail').fill(email)
  await page.getByRole('button', { name: 'Buscar' }).click()
  await page.getByRole('link', { name: 'Rita Telefone' }).click()
  await expect(page.getByText('(21) 99876-5432')).toBeVisible()
  await expect(page.getByRole('link', { name: 'Abrir WhatsApp' })).toHaveAttribute(
    'href',
    'https://wa.me/5521998765432',
  )
  await expect(page.getByText(/\d{2}\/\d{2}\/\d{4}, \d{2}:\d{2} \(Brasília\)/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, 'telefone-ficha-cliente')
})
