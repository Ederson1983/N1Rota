import { expect, test } from '@playwright/test'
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
 * Sprint 04 — fluxos de conta contra a pilha real (Laravel + PostgreSQL com
 * RLS + Mailpit do projeto): confirmação de e-mail e redefinição de senha.
 */

const NEW_PASSWORD = 'outraSenha2026'

test('redefinição de senha pelo e-mail encerra a sessão e troca a senha', async ({ page }) => {
  const email = uniqueEmail('lia')
  await register(page, 'Lia Motorista', email, 'Carro próprio')
  await signOut(page)

  await page.getByRole('link', { name: 'Esqueci minha senha' }).click()
  await page.getByLabel('E-mail').fill(email)
  await page.getByRole('button', { name: 'Enviar link' }).click()
  await expect(page.getByText(/Se houver uma conta com este e-mail/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '21-recuperar-senha')

  await page.goto(await linkFromLatestEmail(email, 'Redefinição de senha do N1Rota'))
  await page.getByLabel('Nova senha', { exact: true }).fill(NEW_PASSWORD)
  await page.getByLabel('Confirme a nova senha', { exact: true }).fill(NEW_PASSWORD)
  await evidence(page, '22-nova-senha')
  await page.getByRole('button', { name: 'Salvar nova senha' }).click()
  await expect(page.getByText('Senha redefinida. Entre com a nova senha.')).toBeVisible()

  // Senha antiga recusada com a mensagem genérica; a nova funciona.
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByText('E-mail ou senha incorretos.')).toBeVisible()

  await page.getByLabel('Senha', { exact: true }).fill(NEW_PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
})

test('pedido para e-mail sem conta tem a mesma resposta', async ({ page }) => {
  await page.goto('/esqueci-senha')
  await page.getByLabel('E-mail').fill(uniqueEmail('ninguem'))
  await page.getByRole('button', { name: 'Enviar link' }).click()
  await expect(page.getByText(/Se houver uma conta com este e-mail/)).toBeVisible()
})

// Desde a Sprint 06 o ambiente E2E publica só o plano fictício de testes (provedor simulado).
test('assinatura mostra a situação real: só o plano de teste e nenhuma cobrança', async ({
  page,
}) => {
  await register(page, 'Rita Motorista', uniqueEmail('rita'), 'Carro alugado')

  await openModule(page, 'Assinatura')
  await expect(page.getByText('Plano de teste (simulado)')).toBeVisible()
  await expect(page.getByText(/cobrança ainda não está habilitada/)).toBeVisible()
  await expect(page.getByRole('heading', { name: 'Histórico' })).toHaveCount(0)
  await expectNoHorizontalScroll(page)
  await evidence(page, '23-assinatura')
})
