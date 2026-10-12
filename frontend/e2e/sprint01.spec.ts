import { expect, test, type Page } from '@playwright/test'
import path from 'node:path'
import { E2E_WEB_URL } from './environment'

/**
 * Fluxo prioritário do doc. mestre §16.1, executado contra a pilha real:
 * conta criada → autenticação → tenant resolvido → dashboard → ganho
 * cadastrado → persistência no PostgreSQL → consulta do próprio lançamento →
 * segundo motorista impedido de acessar esse dado.
 */
const EVIDENCE_DIR = path.resolve(import.meta.dirname, '../../docs/evidence')
const PASSWORD = 'senhaForte123'

function uniqueEmail(label: string): string {
  return `${label}.${Date.now()}.${Math.random().toString(36).slice(2, 7)}@e2e.n1rota.local`
}

async function evidence(page: Page, name: string) {
  const project = test.info().project.name
  await page.screenshot({ path: path.join(EVIDENCE_DIR, `${project}-${name}.png`), fullPage: true })
}

async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  )
  expect(overflow, 'a página não deve ter rolagem horizontal').toBeLessThanOrEqual(0)
}

/**
 * Chamada à API como o SPA a faria: mesmo cookie de sessão e Referer da
 * origem autorizada (o Sanctum só aplica a sessão a origens stateful).
 */
function apiGet(page: Page, apiPath: string) {
  return page.request.get(apiPath, {
    headers: { Accept: 'application/json', Referer: `${E2E_WEB_URL}/` },
  })
}

async function register(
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
  await page.getByLabel('Confirme a senha').fill(PASSWORD)
  await page.getByRole('button', { name: 'Começar →' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
}

async function openEarnings(page: Page) {
  const isMobile = test.info().project.name === 'mobile'
  if (isMobile) {
    await page
      .getByRole('navigation', { name: 'Atalhos' })
      .getByRole('link', { name: 'Registrar' })
      .click()
  } else {
    await page
      .getByRole('navigation', { name: 'Módulos' })
      .getByRole('link', { name: 'Ganhos' })
      .click()
  }
  await expect(page.getByRole('heading', { name: 'Ganhos', level: 1 })).toBeVisible()
}

test('motorista registra ganhos e outro motorista não acessa esses dados', async ({
  page,
  browser,
}) => {
  // Tela de login (evidência visual da identidade preservada).
  await page.goto('/entrar')
  await expect(page.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '01-login')

  // 1. Cadastro → autenticação → tenant resolvido → dashboard.
  const aliceEmail = uniqueEmail('alice')
  await register(page, 'Alice Motorista', aliceEmail, 'Carro alugado')
  await expect(page.getByText('Nenhum ganho registrado neste mês')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '02-dashboard-vazio')

  // 2. Registro de ganho (valores exatos em centavos).
  await openEarnings(page)
  const valueField = page.getByLabel('Valor recebido')
  if (test.info().project.name === 'mobile') {
    await expect(valueField).toBeFocused()
  }
  await valueField.fill('187,35')
  await page.getByLabel('Plataforma').selectOption({ label: '99' })
  await page.getByLabel('Turno').selectOption({ label: 'Noite' })
  await page.getByLabel('Gorjetas').fill('12,65')
  await page.getByLabel('Corridas').fill('14')
  await page.getByLabel('Km rodados').fill('152,4')
  await page.getByLabel('Horas').fill('8')
  await page.getByLabel('Minutos').fill('30')

  const created = page.waitForResponse(
    (response) => response.url().includes('/earnings') && response.request().method() === 'POST',
  )
  await page.getByRole('button', { name: 'Registrar ganho' }).click()
  const createdResponse = await created
  expect(createdResponse.status()).toBe(201)
  const earning = (await createdResponse.json()).data as { id: string; profile_id: string }

  await expect(page.getByText('Ganho registrado!')).toBeVisible()
  const list = page.getByRole('list', { name: 'Ganhos do mês' })
  await expect(list.getByText(/R\$\s200,00/)).toBeVisible()
  await expect(list.getByText('8h30')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '03-ganhos')

  // 3. Edição do próprio lançamento.
  await list.getByRole('button', { name: /Editar/ }).click()
  await expect(page.getByRole('heading', { name: 'Editar ganho' })).toBeVisible()
  await page.getByLabel('Valor recebido').fill('190,00')
  await page.getByRole('button', { name: 'Salvar alterações' }).click()
  await expect(list.getByText(/R\$\s202,65/)).toBeVisible()

  // 4. Consulta do próprio lançamento pela API (sessão real, cookie HttpOnly).
  const ownRead = await apiGet(
    page,
    `/api/v1/profiles/${earning.profile_id}/earnings/${earning.id}`,
  )
  expect(ownRead.status()).toBe(200)
  expect((await ownRead.json()).data.received_total).toBe('202.65')

  // 5. Dashboard consolidado pelo servidor.
  const isMobile = test.info().project.name === 'mobile'
  if (isMobile) {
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
  await expect(page.getByText(/R\$\s202,65/).first()).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '04-dashboard')

  // 6. Segundo motorista, em sessão totalmente separada.
  const bobContext = await browser.newContext({ baseURL: E2E_WEB_URL })
  const bobPage = await bobContext.newPage()
  await register(bobPage, 'Bruno Motorista', uniqueEmail('bruno'), 'Carro próprio')

  const crossRead = await apiGet(
    bobPage,
    `/api/v1/profiles/${earning.profile_id}/earnings/${earning.id}`,
  )
  expect(crossRead.status(), 'leitura cruzada deve ser negada').toBe(404)
  expect(JSON.stringify(await crossRead.json())).not.toContain('202.65')

  const crossList = await apiGet(bobPage, `/api/v1/profiles/${earning.profile_id}/earnings`)
  expect(crossList.status(), 'listagem cruzada deve ser negada').toBe(404)

  await bobPage.goto('/ganhos')
  await expect(bobPage.getByText('Nenhum ganho neste mês')).toBeVisible()
  await bobContext.close()

  // 7. Exclusão com confirmação e saída da conta.
  await openEarnings(page)
  await list.getByRole('button', { name: /Excluir/ }).click()
  const dialog = page.getByRole('dialog', { name: 'Excluir ganho?' })
  await expect(dialog).toBeVisible()
  await evidence(page, '05-confirmar-exclusao')
  await dialog.getByRole('button', { name: 'Excluir' }).click()
  await expect(page.getByText('Nenhum ganho neste mês')).toBeVisible()

  await page
    .getByRole('button', { name: /Trocar perfil ou sair/ })
    .filter({ visible: true })
    .click()
  await page.getByRole('button', { name: 'Sair', exact: true }).filter({ visible: true }).click()
  await expect(page.getByRole('heading', { name: 'Entrar no N1Rota' })).toBeVisible()

  const afterLogout = await apiGet(page, '/api/v1/me')
  expect(afterLogout.status()).toBe(401)

  // 8. Novo login com a mesma conta.
  await page.getByLabel('E-mail').fill(aliceEmail)
  await page.getByLabel('Senha').fill(PASSWORD)
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByRole('heading', { name: 'Dashboard' })).toBeVisible()
})

test('credenciais inválidas exibem mensagem genérica', async ({ page }) => {
  await page.goto('/entrar')
  await page.getByLabel('E-mail').fill(uniqueEmail('inexistente'))
  await page.getByLabel('Senha').fill('qualquer123')
  await page.getByRole('button', { name: 'Entrar' }).click()
  await expect(page.getByRole('alert')).toHaveText('E-mail ou senha incorretos.')
})
