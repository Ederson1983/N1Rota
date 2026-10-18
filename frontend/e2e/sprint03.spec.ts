import { expect, test, type Page } from '@playwright/test'
import {
  evidence,
  expectNoHorizontalScroll,
  goHome,
  openModule,
  register,
  uniqueEmail,
} from './helpers'

/**
 * Módulos M06–M12 contra a pilha real (Laravel + PostgreSQL + React):
 * despesas, dívidas, veículo, manutenção, aluguel, MEI e relatórios.
 */

const field = (page: Page, name: string) => page.getByRole('textbox', { name, exact: true })

test('carro próprio: despesas, dívidas, veículo, manutenção, MEI e relatório', async ({ page }) => {
  await register(page, 'Marta Motorista', uniqueEmail('marta'), 'Carro próprio')

  // M06 — despesa recorrente e pagamento do mês.
  await openModule(page, 'Despesas pessoais')
  await field(page, 'Valor mensal').fill('1.200')
  await field(page, 'Dia do vencimento').fill('5')
  await page.getByRole('button', { name: 'Adicionar despesa' }).click()
  await expect(page.getByText('Despesa adicionada!')).toBeVisible()
  await page.getByRole('button', { name: 'Marcar como pago' }).click()
  await expect(page.getByText('Pagamento registrado.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Desfazer pagamento' })).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '12-despesas')

  // M07 — dívida com parcelas e pagamento.
  await openModule(page, 'Dívidas & parcelas')
  await field(page, 'Descrição').fill('Cartão de crédito')
  await field(page, 'Total da dívida').fill('1.500')
  await field(page, 'Valor da parcela').fill('500')
  await field(page, 'Número de parcelas').fill('3')
  await page.getByRole('button', { name: 'Adicionar dívida' }).click()
  await expect(page.getByText('Dívida adicionada com 3 parcelas.')).toBeVisible()
  await page.getByRole('button', { name: /Pagar parcela 1/ }).click()
  await expect(page.getByText('Parcela paga!')).toBeVisible()
  await expect(page.getByText('1/3 parcelas pagas')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '13-dividas')

  // M10 — veículo (cenário C1 do Rota Livre: total 1.450,00).
  await openModule(page, 'Veículo & depreciação')
  await field(page, 'Modelo / nome').fill('HB20 2022')
  await field(page, 'Km atual').fill('54500')
  await field(page, 'Km rodados por mês').fill('3000')
  await field(page, 'Valor de compra').fill('50000')
  await field(page, 'Valor residual estimado').fill('30000')
  await field(page, 'IPVA por mês').fill('100')
  await field(page, 'Seguro por mês').fill('150')
  await field(page, 'Combustível por mês').fill('600')
  await page.getByRole('button', { name: 'Salvar veículo' }).click()
  await expect(page.getByText('Veículo salvo!')).toBeVisible()
  await expect(page.getByRole('region', { name: 'Custo total do veículo por mês' })).toContainText(
    /R\$\s1\.450,00/,
  )
  await expectNoHorizontalScroll(page)
  await evidence(page, '14-veiculo')

  // M09 — manutenção com alerta de revisão próxima.
  await openModule(page, 'Manutenção')
  await field(page, 'Km atual').fill('50000')
  await field(page, 'Custo').fill('250')
  await field(page, 'Próxima revisão (km)').fill('55000')
  await page.getByRole('button', { name: 'Registrar manutenção' }).click()
  await expect(page.getByText('Manutenção registrada!')).toBeVisible()
  await expect(page.getByText('Em breve', { exact: true })).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '15-manutencao')

  // M11 — MEI com limite informado pelo motorista.
  await openModule(page, 'MEI & impostos')
  await field(page, 'Faturamento bruto').fill('7000')
  await field(page, 'Valor do DAS').fill('80,90')
  await page.getByRole('button', { name: 'Salvar lançamento' }).click()
  await expect(page.getByText('Lançamento salvo!')).toBeVisible()
  // Limite por ano de referência (rótulo traz o ano corrente).
  await page.getByRole('textbox', { name: /^Limite anual de \d{4}$/ }).fill('9000')
  await page.getByRole('button', { name: 'Salvar limite' }).click()
  // 7.000 de 9.000 = 77,78%: faixa de atenção (≥ 75% e < 90%).
  await expect(page.getByText(/já passou de 75% do limite anual que você informou/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '16-mei')

  // M12 — relatório mensal e CSV.
  await openModule(page, 'Relatórios', 'Relatório mensal')
  await expect(page.getByRole('region', { name: 'Balanço do mês' })).toBeVisible()
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Exportar CSV' }).click()
  expect((await download).suggestedFilename()).toMatch(/^n1rota-relatorio-\d{4}-\d{2}\.csv$/)
  await expectNoHorizontalScroll(page)
  await evidence(page, '17-relatorio')

  // Régua: veículo, despesas, parcelas e DAS agora vêm dos módulos.
  await openModule(page, 'Meta do Dia', 'Minha Meta de Hoje')
  await field(page, 'Renda desejada').fill('3000')
  await field(page, 'Reserva de emergência (%)').fill('0')
  await field(page, 'Taxa da plataforma (%)').fill('22')
  await field(page, 'Dias de trabalho no mês').fill('22')
  await page.getByRole('button', { name: 'Salvar e calcular' }).click()
  await expect(page.getByText('Cadastrado').first()).toBeVisible()
  await expect(page.getByText(/R\$\s1\.450,00/).first()).toBeVisible()
  await evidence(page, '18-regua-integrada')

  await goHome(page)
  await expect(page.getByRole('region', { name: 'Balanço do mês' })).toContainText('Saldo final')
  await expectNoHorizontalScroll(page)
  await evidence(page, '19-dashboard-sprint03')
})

test('carro alugado: aluguel semanal e pagamentos', async ({ page }) => {
  await register(page, 'Rui Motorista', uniqueEmail('rui'), 'Carro alugado')

  await openModule(page, 'Aluguel semanal')
  await field(page, 'Valor semanal').fill('900')
  await field(page, 'Combustível por dia').fill('40')
  await page.getByRole('button', { name: 'Salvar configuração' }).click()
  await expect(page.getByText('Configuração salva!')).toBeVisible()
  await expect(page.getByText(/R\$\s150,00/).first()).toBeVisible()

  await page.getByRole('button', { name: 'Registrar pagamento' }).click()
  await expect(page.getByText('Pagamento registrado!')).toBeVisible()
  await expect(page.getByText(/6 dias trabalhados/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '20-aluguel')
})
