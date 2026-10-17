import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { expect, test, type Page } from '@playwright/test'
import { backendEnv } from './environment'
import {
  PASSWORD,
  evidence,
  expectNoHorizontalScroll,
  register,
  signOut,
  uniqueEmail,
} from './helpers'
import { linkFromLatestEmail } from './mailbox'

/**
 * Sprint 06 — funil comercial contra a pilha real, com o provedor de
 * pagamento SIMULADO: anúncio → /contratar → pagamento → webhook →
 * ativação por e-mail → perfil → Dashboard.
 */

const AD_QUERY =
  '?utm_source=instagram&utm_medium=paid_social&utm_campaign=e2e-lancamento&fbclid=e2eclick&lp=/produtos/n1rota/'

/** Requisições a domínios de anúncio: nenhuma pode acontecer sem consentimento. */
function watchTrackers(page: Page): string[] {
  const hits: string[] = []
  page.on('request', (request) => {
    if (/facebook\.(net|com)|googletagmanager|google-analytics|doubleclick/.test(request.url())) {
      hits.push(request.url())
    }
  })
  return hits
}

async function decideCookies(page: Page, choice: 'Recusar opcionais' | 'Aceitar todos') {
  await page.getByRole('button', { name: choice }).click()
  await expect(page.getByRole('heading', { name: 'Cookies e medição' })).toBeHidden()
}

async function identify(page: Page, name: string, email: string) {
  // Sem o aceite explícito dos termos, a contratação não avança.
  await page.getByRole('button', { name: 'Continuar para o pagamento' }).click()
  await expect(
    page.getByText('Para continuar, aceite os Termos de Uso e a Política de Privacidade.'),
  ).toBeVisible()
  await page.getByLabel('Seu nome').fill(name)
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel(/Li e aceito os Termos de Uso/).check()
  await page.getByRole('button', { name: 'Continuar para o pagamento' }).click()
  await expect(page.getByText('PROVEDOR DE PAGAMENTO SIMULADO')).toBeVisible()
}

function simulate(reference: string, outcome: string) {
  execFileSync('php', ['artisan', 'n1rota:sales:simulate', reference, outcome], {
    cwd: path.resolve(import.meta.dirname, '../../backend'),
    env: backendEnv(),
  })
}

test('anúncio → contratação → pagamento aprovado → ativação → perfil → Dashboard', async ({
  page,
}) => {
  const trackers = watchTrackers(page)
  const email = uniqueEmail('rafa')

  await page.goto(`/contratar${AD_QUERY}`)
  await expect(page.getByRole('heading', { name: 'Comece a usar o N1Rota' })).toBeVisible()
  await expect(page.getByText('Plano de teste (simulado)')).toBeVisible()
  await expect(page.getByText('Ambiente de testes · sem cobrança real')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '30-contratar')
  await decideCookies(page, 'Recusar opcionais')

  await identify(page, 'Rafa Motorista', email)
  await expectNoHorizontalScroll(page)
  await evidence(page, '31-pagamento-simulado')

  // Retorno do checkout sem pagamento: nada é liberado.
  const intentUrl = await (async () => {
    await page.getByRole('button', { name: /Desistir e voltar/ }).click()
    await expect(page.getByRole('heading', { name: 'Pagamento não finalizado' })).toBeVisible()
    return page.url()
  })()
  await page.getByRole('button', { name: 'Tentar pagar de novo' }).click()
  await page.getByRole('button', { name: 'Aprovar pagamento' }).click()

  await expect(page.getByRole('heading', { name: 'Pagamento confirmado!' })).toBeVisible()
  await expect(page.getByText(/Enviamos um link para r\*\*\*\*@e\*\*\*\*/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '32-pagamento-confirmado')

  // Recarregar a página de retorno mantém o estado vindo do servidor.
  await page.goto(intentUrl.split('?')[0])
  await expect(page.getByRole('heading', { name: 'Pagamento confirmado!' })).toBeVisible()

  await page.goto(await linkFromLatestEmail(email, 'Ative sua conta do N1Rota'))
  await expect(page.getByRole('heading', { name: 'Crie sua senha, Rafa' })).toBeVisible()
  await page.getByLabel('Nova senha', { exact: true }).fill(PASSWORD)
  await page.getByLabel('Confirme a senha', { exact: true }).fill(PASSWORD)
  await expectNoHorizontalScroll(page)
  await evidence(page, '33-ativacao')
  await page.getByRole('button', { name: 'Ativar e entrar' }).click()

  await expect(page.getByRole('heading', { name: 'Bem-vindo, Rafa!' })).toBeVisible()
  await page.getByRole('radio', { name: /Carro alugado/ }).check()
  await evidence(page, '34-perfil')
  await page.getByRole('button', { name: 'Ir para o Dashboard' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard', level: 1 })).toBeVisible()
  await expectNoHorizontalScroll(page)

  expect(trackers, 'sem consentimento, nenhuma tag de anúncio é carregada').toEqual([])
})

test('pagamento pendente é confirmado depois pelo provedor; recusado permite nova tentativa', async ({
  page,
}) => {
  const email = uniqueEmail('sara')
  await page.goto('/contratar')
  await decideCookies(page, 'Recusar opcionais')
  await identify(page, 'Sara Motorista', email)
  const reference = page.url().split('/').pop() as string

  await page.getByRole('button', { name: /Deixar pendente/ }).click()
  await expect(page.getByRole('heading', { name: 'Pagamento em processamento' })).toBeVisible()
  await evidence(page, '35-pendente')

  // Confirmação atrasada (webhook do provedor) — a página acompanha sozinha.
  simulate(reference, 'approve')
  await expect(page.getByRole('heading', { name: 'Pagamento confirmado!' })).toBeVisible({
    timeout: 20_000,
  })

  const other = uniqueEmail('tito')
  await page.goto('/contratar')
  await identify(page, 'Tito Motorista', other)
  await page.getByRole('button', { name: 'Recusar pagamento' }).click()
  await expect(page.getByRole('heading', { name: 'Pagamento recusado' })).toBeVisible()
  await page.getByRole('button', { name: 'Tentar pagar de novo' }).click()
  await expect(page.getByText('PROVEDOR DE PAGAMENTO SIMULADO')).toBeVisible()
})

test('quem já tem conta entra antes e a assinatura vai para a própria conta', async ({ page }) => {
  const email = uniqueEmail('ugo')
  await register(page, 'Ugo Motorista', email, 'Carro próprio')
  await signOut(page)

  await page.goto(`/contratar${AD_QUERY}`)
  await decideCookies(page, 'Recusar opcionais')
  await page.getByLabel('Seu nome').fill('Outra Pessoa')
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel(/Li e aceito os Termos de Uso/).check()
  await page.getByRole('button', { name: 'Continuar para o pagamento' }).click()
  await expect(page.getByText('Este e-mail já tem uma conta no N1Rota.')).toBeVisible()
  await page.getByRole('button', { name: 'Entrar para continuar' }).click()

  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()

  await expect(page).toHaveURL(/\/contratar\?utm_source=instagram/)
  await expect(page.getByText('Você está conectado como')).toBeVisible()
  await page.getByLabel(/Li e aceito os Termos de Uso/).check()
  await page.getByRole('button', { name: 'Continuar para o pagamento' }).click()
  await page.getByRole('button', { name: 'Aprovar pagamento' }).click()
  await expect(page.getByText('A assinatura já está ativa na sua conta.')).toBeVisible()

  await page.goto('/assinatura')
  await expect(page.getByText(/Ativa/).first()).toBeVisible()
})

test('com consentimento de publicidade e sem IDs configurados, nenhuma tag é carregada', async ({
  page,
}) => {
  const trackers = watchTrackers(page)
  await page.goto('/contratar')
  await decideCookies(page, 'Aceitar todos')
  await identify(page, 'Vera Motorista', uniqueEmail('vera'))
  expect(trackers, 'Meta/Google só carregam com IDs configurados no servidor').toEqual([])

  // Preferências podem ser revistas a qualquer momento.
  await page.goto('/contratar')
  await page.getByRole('button', { name: 'Preferências de cookies' }).click()
  await expect(page.getByRole('dialog', { name: 'Preferências de cookies' })).toBeVisible()
  await page.getByRole('checkbox', { name: /Publicidade/ }).uncheck()
  await page.getByRole('button', { name: 'Salvar escolha' }).click()
  const stored = await page.evaluate(() =>
    JSON.parse(localStorage.getItem('n1rota:consent:v1') ?? '{}'),
  )
  expect(stored).toMatchObject({ analytics: true, advertising: false })
})
