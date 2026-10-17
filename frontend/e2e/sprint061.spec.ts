import { execFileSync } from 'node:child_process'
import { readFile } from 'node:fs/promises'
import path from 'node:path'
import { expect, test, type Page } from '@playwright/test'
import { backendEnv } from './environment'
import {
  evidence,
  expectNoHorizontalScroll,
  isMobile,
  openModule,
  register,
  uniqueEmail,
} from './helpers'

/**
 * Sprint 06.1 — gestão comercial no painel (com clientes FICTÍCIOS do
 * provedor simulado), relatório em PDF, central da assinatura e navegação
 * móvel, contra a pilha real.
 */

const BACKEND = path.resolve(import.meta.dirname, '../../backend')

function artisan(...args: string[]): string {
  return execFileSync('php', ['artisan', ...args], {
    cwd: BACKEND,
    env: backendEnv(),
    encoding: 'utf8',
  })
}

async function loginAsNewAdmin(page: Page, role: 'owner' | 'manager' | 'viewer') {
  const email = uniqueEmail(`painel-${role}`)
  const output = artisan('n1rota:admin:create', email, 'Equipe E2E', `--role=${role}`)
  const password = /Senha \(exibida uma única vez\): (\S+)/.exec(output)?.[1] ?? ''
  expect(password.length).toBeGreaterThanOrEqual(24)

  await page.goto('/admin')
  await page.getByLabel('E-mail').fill(email)
  await page.getByLabel('Senha', { exact: true }).fill(password)
  await page.getByRole('button', { name: 'Entrar no painel' }).click()
  await expect(page.getByRole('heading', { name: 'Visão geral' })).toBeVisible()
}

async function openArea(page: Page, name: string) {
  await page
    .getByRole('navigation', { name: 'Painel' })
    .getByRole('link', { name, exact: true })
    .click()
  await expect(page.getByRole('heading', { name, level: 1 })).toBeVisible()
}

test('equipe opera assinaturas, financeiro, planos e termos com dados simulados', async ({
  page,
}) => {
  // Cenários fictícios recriados a cada execução (o outro projeto altera alguns).
  artisan('n1rota:dev:scenarios', '--reset')
  artisan('n1rota:dev:scenarios')
  await loginAsNewAdmin(page, 'owner')

  // Visão geral: dados simulados identificados, MRR e alertas reais do banco.
  await expect(page.getByText('Dados simulados', { exact: true })).toBeVisible()
  await expect(page.getByText('MRR atual')).toBeVisible()
  await expect(page.getByText(/assinatura\(s\) com pagamento pendente/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '30-painel-visao-geral')

  await openArea(page, 'Clientes')
  await page.getByLabel('Nome ou e-mail').fill('cenarios.n1rota.local')
  await page.getByRole('button', { name: 'Buscar' }).click()
  await expect(page.getByText(/^1[0-9] cliente\(s\)$/)).toBeVisible()
  await expectNoHorizontalScroll(page)

  // Assinatura inadimplente: o provedor simulado aprova a nova tentativa.
  await openArea(page, 'Assinaturas')
  await page.getByLabel('Cliente (nome ou e-mail)').fill('inadimplente@cenarios')
  await page.getByRole('button', { name: 'Buscar' }).click()
  await page.getByRole('link', { name: 'Cliente fictício Inadimplente' }).click()
  await expect(page.getByText('Assinatura simulada')).toBeVisible()
  await page.getByLabel('Cenário do provedor simulado').selectOption('payment_succeeded')
  await page.getByRole('button', { name: 'Aplicar cenário (simulação)' }).click()
  await expect(page.getByText('Cenário simulado aplicado.')).toBeVisible()
  const summary = page.getByRole('region', { name: 'Cliente fictício Inadimplente' })
  await expect(summary.getByText('Ativa', { exact: true })).toBeVisible()

  // Cancelamento pela equipe: ao fim do período, com motivo e auditoria.
  await page.getByLabel('Motivo (registrado na auditoria)').fill('Pedido do cliente pelo WhatsApp')
  await page.getByRole('button', { name: 'Cancelar assinatura' }).click()
  await expect(page.getByText('Cancelamento agendado para o fim do período.')).toBeVisible()
  await expect(page.getByRole('button', { name: 'Desfazer cancelamento' })).toBeVisible()
  await page
    .getByLabel('Nova observação (não pode ser apagada)')
    .fill('Cliente pediu para cancelar ao fim do mês.')
  await page.getByRole('button', { name: 'Registrar observação' }).click()
  await expect(page.getByText('Cliente pediu para cancelar ao fim do mês.')).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '31-painel-assinatura')

  await openArea(page, 'Financeiro')
  await expect(page.getByText('Líquido de estornos')).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Estornado' }).first()).toBeVisible()
  await expect(page.getByRole('heading', { name: /Cobranças \(\d+\)/ })).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '32-painel-financeiro')

  // Plano: rascunho → publicação com confirmação do preço digitado.
  await openArea(page, 'Planos')
  const code = `e2e-${Date.now()}`
  const form = page.getByRole('region', { name: 'Novo plano' })
  await form.getByLabel('Nome').fill(`Plano E2E ${code}`)
  await form.getByLabel(/^Código/).fill(code)
  await form.getByLabel('Preço (R$)').fill('19,90')
  await form.getByLabel('Plano de teste (só existe em desenvolvimento)').check()
  await form.getByRole('button', { name: 'Criar rascunho' }).click()
  const plan = page.getByRole('region', { name: new RegExp(`Plano E2E ${code}`) })
  await expect(plan.getByText('Rascunho · teste')).toBeVisible()
  await plan.getByLabel(/Para publicar, digite o preço/).fill('19,90')
  await plan.getByRole('button', { name: 'Publicar' }).click()
  await expect(plan.getByText('Publicado · teste')).toBeVisible()
  await expectNoHorizontalScroll(page)

  // Termos: rascunho → aprovação com revisão → publicação.
  await openArea(page, 'Contratos e termos')
  const editor = page.getByRole('region', { name: 'Nova versão (rascunho)' })
  await editor.getByLabel('Documento').selectOption('subscription_contract')
  await editor.getByLabel('Título').fill('Contrato de Assinatura (teste E2E)')
  await editor.getByLabel('Início da vigência').fill(new Date().toISOString().slice(0, 10))
  await editor
    .getByLabel('Texto completo')
    .fill(
      'Texto fictício usado apenas no teste automatizado do painel. Não é um contrato real da NISSITECH.',
    )
  await editor.getByRole('button', { name: 'Criar rascunho' }).click()
  await expect(page.getByRole('heading', { name: 'Documento legal' })).toBeVisible()
  await page.getByLabel('Revisei o texto completo desta versão').check()
  await page.getByRole('button', { name: 'Aprovar versão' }).click()
  await expect(page.getByText('Versão aprovada.')).toBeVisible()
  await page.getByRole('button', { name: /Publicar versão/ }).click()
  await expect(page.getByText('Versão publicada.')).toBeVisible()
  await evidence(page, '33-painel-termos')

  await openArea(page, 'Configurações')
  await expect(page.getByText(/simulated \(simulado\)/)).toBeVisible()
  await openArea(page, 'Auditoria')
  await expect(page.getByRole('cell', { name: 'Cenário simulado aplicado' }).first()).toBeVisible()
  await expect(page.getByRole('cell', { name: 'Documento legal publicado' }).first()).toBeVisible()
  await expectNoHorizontalScroll(page)
})

test('motorista gera o PDF, cancela e desfaz pela central da assinatura e navega pela gaveta', async ({
  page,
}) => {
  const email = uniqueEmail('central')
  await register(page, 'Rita Motorista', email, 'Carro próprio')

  // Relatório em PDF gerado no servidor.
  await openModule(page, 'Relatórios', 'Relatório mensal')
  const download = page.waitForEvent('download')
  await page.getByRole('button', { name: 'Gerar PDF' }).click()
  const pdf = await download
  expect(pdf.suggestedFilename()).toMatch(/^n1rota-relatorio-\d{4}-\d{2}\.pdf$/)
  expect((await readFile(await pdf.path())).subarray(0, 5).toString()).toBe('%PDF-')

  // Contratação simulada pela tela de assinatura, aprovada pelo provedor simulado.
  await page.goto('/assinatura')
  // Aceite explícito dos termos e do contrato antes de assinar.
  await page.getByLabel(/Li e aceito os/).check()
  await page.getByRole('button', { name: 'Assinar (simulação)' }).first().click()
  artisan('n1rota:billing:simulate', email, 'payment_succeeded')
  await page.reload()
  const contract = page.getByRole('region', { name: 'Contrato' })
  await expect(contract.getByText('Automática ao fim de cada período')).toBeVisible()
  await contract.getByRole('button', { name: 'Cancelar assinatura' }).click()
  await page.getByRole('dialog').getByRole('button', { name: 'Cancelar assinatura' }).click()
  await expect(page.getByText('Cancelamento solicitado', { exact: true }).first()).toBeVisible()
  await expect(contract.getByText(/Não será renovada/)).toBeVisible()
  await expectNoHorizontalScroll(page)
  await evidence(page, '34-assinatura-cancelamento')
  await contract.getByRole('button', { name: 'Desfazer cancelamento' }).click()
  await expect(contract.getByText('Automática ao fim de cada período')).toBeVisible()

  if (isMobile()) {
    // Gaveta à esquerda; o "voltar" do aparelho fecha a gaveta sem sair da página.
    await page.getByRole('button', { name: 'Mais' }).click()
    const drawer = page.getByRole('dialog', { name: 'Menu de módulos' })
    await expect(drawer).toBeVisible()
    // Ao fim da animação de entrada, a gaveta encosta na borda esquerda.
    await expect.poll(async () => (await drawer.boundingBox())?.x).toBe(0)
    await evidence(page, '35-gaveta-esquerda')
    await page.goBack()
    await expect(drawer).toBeHidden()
    await expect(page).toHaveURL(/\/assinatura$/)

    // Navegar pela gaveta e voltar leva à página anterior, não à gaveta.
    await page.getByRole('button', { name: 'Mais' }).click()
    await drawer.getByRole('link', { name: 'Relatórios' }).click()
    await expect(page.getByRole('heading', { name: 'Relatório mensal' })).toBeVisible()
    await page.goBack()
    await expect(page).toHaveURL(/\/assinatura$/)
    await expect(drawer).toBeHidden()
  }
})
