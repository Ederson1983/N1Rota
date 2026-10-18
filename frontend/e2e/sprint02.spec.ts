import { expect, test, type Page } from '@playwright/test'
import { E2E_WEB_URL } from './environment'
import {
  apiGet,
  evidence,
  expectNoHorizontalScroll,
  goHome,
  isMobile,
  openModule,
  openRegister,
  register,
  uniqueEmail,
} from './helpers'

/**
 * Núcleo financeiro F1 (Sprint 02) contra a pilha real: Régua do Dia,
 * custos operacionais, metas, Dashboard integrado e perfil do motorista.
 */

async function openDailyTarget(page: Page) {
  if (isMobile()) {
    await page
      .getByRole('navigation', { name: 'Atalhos' })
      .getByRole('link', { name: 'Meta do Dia' })
      .click()
    await expect(page.getByRole('heading', { name: 'Minha Meta de Hoje', level: 1 })).toBeVisible()
  } else {
    await openModule(page, 'Meta do Dia', 'Minha Meta de Hoje')
  }
}

async function configureDailyTarget(page: Page) {
  const field = (name: string) => page.getByRole('textbox', { name, exact: true })

  await field('Renda desejada').fill('3000')
  await field('Despesas pessoais fixas').fill('1500')
  await field('Parcelas de dívidas').fill('500')
  await field('Tributos (DAS MEI)').fill('75,90')
  await field('Custos do veículo previstos').fill('1.450')
  await field('Reserva de emergência (%)').fill('10')
  await field('Taxa da plataforma (%)').fill('22')
  await field('Dias de trabalho no mês').fill('22')
  await page.getByRole('button', { name: 'Salvar e calcular' }).click()
  await expect(page.getByText('Meta do Dia configurada!')).toBeVisible()
}

test('Meta do Dia, custos, metas e perfil com dados reais', async ({ page }) => {
  await register(page, 'Rita Motorista', uniqueEmail('rita'), 'Carro próprio')

  // 1. Régua: sem parâmetros, nada de valores fictícios.
  await openDailyTarget(page)
  await expect(page.getByText('Ainda não há parâmetros para este perfil')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '06-regua-configurar')

  await configureDailyTarget(page)
  const today = page.getByRole('region', { name: 'Meta de hoje' })
  await expect(today).toContainText('Precisa acelerar')
  // Necessidade igual ao "Total necessário" do Rota Livre (cenário C1): 6.825,90; bruto 8.751,15.
  await expect(page.getByText(/R\$\s6\.825,90/).first()).toBeVisible()
  await expect(page.getByText(/R\$\s8\.751,15/)).toBeVisible()

  // 2. Ganho de hoje atualiza o progresso.
  await openRegister(page, 'Ganho')
  await page.getByLabel('Valor recebido').fill('200')
  await page.getByRole('button', { name: 'Registrar ganho' }).click()
  await expect(page.getByText('Ganho registrado!')).toBeVisible()

  await openDailyTarget(page)
  await expect(today.getByText(/R\$\s200,00/)).toBeVisible()
  await page.getByText('Como a Meta do Dia é calculada').click()
  await expectNoHorizontalScroll(page)
  await evidence(page, '07-regua')

  // 3. Custo operacional com litros (só para combustível).
  await openRegister(page, 'Custo')
  await page.getByLabel('Valor do custo').fill('120')
  await page.getByLabel('Litros').fill('30')
  await page.getByRole('button', { name: 'Registrar custo' }).click()
  await expect(page.getByText('Custo registrado!')).toBeVisible()
  const costs = page.getByRole('list', { name: 'Custos do mês' })
  await expect(costs.getByText(/R\$\s120,00/)).toBeVisible()
  await expect(costs.getByText('30 L')).toBeVisible()

  await page.getByLabel('Categoria', { exact: true }).selectOption({ label: 'Pedágio' })
  await expect(page.getByLabel('Litros')).toHaveCount(0)
  await page.getByLabel('Valor do custo').fill('12,40')
  await page.getByRole('button', { name: 'Registrar custo' }).click()
  await expect(costs.getByText(/R\$\s12,40/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '08-custos')

  await page
    .getByRole('group', { name: 'Filtrar por categoria' })
    .getByRole('button', { name: 'Pedágio' })
    .click()
  await expect(costs.locator('li')).toHaveCount(1)

  // 4. Metas.
  await openModule(page, 'Metas')
  await page.getByLabel('Recebido no mês').fill('6000')
  await page.getByLabel('Recebido por dia').fill('180')
  await page.getByLabel('Corridas').fill('400')
  await page.getByRole('button', { name: 'Salvar metas' }).click()
  await expect(page.getByText('Metas salvas!')).toBeVisible()
  await expect(
    page.getByRole('list', { name: 'Recebido por dia da semana' }).locator('li'),
  ).toHaveCount(7)
  await expect(page.getByLabel('Meta diária atingida')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '09-metas')

  // 5. Dashboard integrado: recebido 200 − custos 132,40 = 67,60.
  await goHome(page)
  await expect(page.getByText(/R\$\s132,40/).first()).toBeVisible()
  await expect(page.getByText(/R\$\s67,60/).first()).toBeVisible()
  await expect(page.getByRole('region', { name: 'Meta do Dia' })).toContainText('Precisa acelerar')
  await expectNoHorizontalScroll(page)
  await evidence(page, '10-dashboard-sprint02')

  // 6. Perfil do motorista.
  await openModule(page, 'Meu perfil')
  await page.getByLabel('Cidade', { exact: true }).fill('Campinas')
  await page.getByRole('checkbox', { name: 'Uber' }).check()
  await page.getByRole('checkbox', { name: '99' }).check()
  await page.getByRole('button', { name: 'Salvar dados' }).click()
  await expect(page.getByText('Dados salvos!')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '11-perfil')

  // 7. Perfil alugado não herda a Régua do carro próprio (correção L14).
  await page.getByRole('button', { name: 'Criar perfil' }).click()
  await expect(page.getByText('Perfil Carro alugado ativado.')).toBeVisible()
  await openDailyTarget(page)
  await expect(page.getByText('Ainda não há parâmetros para este perfil')).toBeVisible()
})

test('outro motorista não acessa custos, Meta do Dia ou metas', async ({ page, browser }) => {
  await register(page, 'Paula Motorista', uniqueEmail('paula'), 'Carro próprio')
  const context = await apiGet(page, '/api/v1/tenant-context')
  const profileId = (await context.json()).data.profiles[0].id as string

  await openRegister(page, 'Custo')
  await page.getByLabel('Valor do custo').fill('50')
  const created = page.waitForResponse(
    (response) =>
      response.url().includes('/operating-expenses') && response.request().method() === 'POST',
  )
  await page.getByRole('button', { name: 'Registrar custo' }).click()
  const expenseId = ((await (await created).json()).data as { id: string }).id

  const intruderContext = await browser.newContext({ baseURL: E2E_WEB_URL })
  const intruder = await intruderContext.newPage()
  await register(intruder, 'Intruso', uniqueEmail('intruso'), 'Carro próprio')

  for (const resource of [
    `operating-expenses/${expenseId}`,
    'operating-expenses',
    'daily-target',
    'financial-settings',
    'goals',
  ]) {
    const response = await apiGet(intruder, `/api/v1/profiles/${profileId}/${resource}`)
    expect(response.status(), `acesso cruzado a ${resource}`).toBe(404)
  }

  await intruderContext.close()
})
