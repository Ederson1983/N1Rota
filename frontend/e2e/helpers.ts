import { expect, test, type Page } from '@playwright/test'
import path from 'node:path'
import { E2E_WEB_URL } from './environment'
import { linkFromLatestEmail } from './mailbox'

const EVIDENCE_DIR = path.resolve(import.meta.dirname, '../../docs/evidence')

export const PASSWORD = 'senhaForte123'

export function isMobile(): boolean {
  return test.info().project.name.startsWith('mobile')
}

export function uniqueEmail(label: string): string {
  return `${label}.${Date.now()}.${Math.random().toString(36).slice(2, 7)}@e2e.n1rota.local`
}

export async function evidence(page: Page, name: string) {
  const project = test.info().project.name
  await page.screenshot({ path: path.join(EVIDENCE_DIR, `${project}-${name}.png`), fullPage: true })
}

export async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  )
  expect(overflow, 'a página não deve ter rolagem horizontal').toBeLessThanOrEqual(0)
}

/**
 * Chamada à API como o SPA a faria: mesmo cookie de sessão e Referer da
 * origem autorizada (o Sanctum só aplica a sessão a origens stateful).
 */
export function apiGet(page: Page, apiPath: string) {
  return page.request.get(apiPath, {
    headers: { Accept: 'application/json', Referer: `${E2E_WEB_URL}/` },
  })
}

export async function register(
  page: Page,
  name: string,
  email: string,
  profile: 'Carro próprio' | 'Carro alugado',
) {
  await page.goto('/cadastro')
  await page.getByRole('radio', { name: new RegExp(profile) }).check()
  await page.getByLabel('Seu nome').fill(name)
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByLabel('Confirme a senha', { exact: true }).fill(PASSWORD)
  await page.getByRole('button', { name: 'Começar →' }).click()
  await confirmEmail(page, email)
}

/** Confirma o e-mail pelo link recebido no Mailpit, como faria o motorista. */
export async function confirmEmail(page: Page, email: string) {
  await expect(page.getByRole('heading', { name: 'Confirme seu e-mail' })).toBeVisible()
  await page.goto(await linkFromLatestEmail(email, 'Confirme seu e-mail no N1Rota'))
  await expect(page.getByText('E-mail confirmado!')).toBeVisible()
  await page.getByRole('link', { name: 'Ir para o N1Rota' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

/** Abre um módulo: no celular pelo menu "Mais", no desktop pela sidebar. */
export async function openModule(page: Page, name: string, heading = name) {
  if (isMobile()) {
    await page
      .getByRole('navigation', { name: 'Atalhos' })
      .getByRole('button', { name: 'Mais' })
      .click()
    await page.getByRole('dialog', { name: 'Menu de módulos' }).getByRole('link', { name }).click()
  } else {
    await page.getByRole('navigation', { name: 'Módulos' }).getByRole('link', { name }).click()
  }
  await expect(page.getByRole('heading', { name: heading, level: 1 })).toBeVisible()
}

/** Registro rápido: no celular pela folha "Registrar" (ganho ou custo). */
export async function openRegister(page: Page, kind: 'Ganho' | 'Custo') {
  const module = kind === 'Ganho' ? 'Ganhos' : 'Custos operacionais'

  if (isMobile()) {
    await page
      .getByRole('navigation', { name: 'Atalhos' })
      .getByRole('button', { name: 'Registrar' })
      .click()
    await page
      .getByRole('dialog', { name: 'O que você quer registrar?' })
      .getByRole('link', { name: new RegExp(kind) })
      .click()
    await expect(page.getByRole('heading', { name: module, level: 1 })).toBeVisible()
  } else {
    await openModule(page, module)
  }
}

export async function goHome(page: Page) {
  if (isMobile()) {
    await page
      .getByRole('navigation', { name: 'Atalhos' })
      .getByRole('link', { name: 'Início' })
      .click()
  } else {
    await page
      .getByRole('navigation', { name: 'Módulos' })
      .getByRole('link', { name: 'Dashboard' })
      .click()
  }
  await expect(page.getByRole('heading', { name: 'Dashboard', level: 1 })).toBeVisible()
}

export async function signOut(page: Page) {
  if (isMobile()) {
    // Celular: "Sair" fica ao final do menu "Mais"; o seletor do topo só troca perfil.
    await page
      .getByRole('navigation', { name: 'Atalhos' })
      .getByRole('button', { name: 'Mais' })
      .click()
    await page
      .getByRole('dialog', { name: 'Menu de módulos' })
      .getByRole('button', { name: 'Sair', exact: true })
      .click()
  } else {
    await page
      .getByRole('button', { name: /Trocar perfil ou sair/ })
      .filter({ visible: true })
      .click()
    await page.getByRole('button', { name: 'Sair', exact: true }).filter({ visible: true }).click()
  }
  await expect(page.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
}
