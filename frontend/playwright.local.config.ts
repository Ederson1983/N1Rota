import { defineConfig, devices } from '@playwright/test'

/**
 * Fluxo integrado local (site Nissitech → N1Rota) contra os serviços já em
 * execução pelo inicializador do workspace (C:\dev\Nissitech-Workspace).
 * Não sobe servidores e usa o banco de desenvolvimento, só com contas fictícias.
 * Uso: npm run test:local-flow
 */
export default defineConfig({
  testDir: './e2e-local',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  timeout: 180_000,
  expect: { timeout: 20_000 },
  reporter: [['list']],
  use: {
    baseURL: process.env.N1ROTA_LOCAL_URL ?? 'http://localhost:5173',
    channel: 'chrome',
    locale: 'pt-BR',
    timezoneId: 'America/Sao_Paulo',
    trace: 'retain-on-failure',
  },
  projects: [
    { name: 'desktop', use: { viewport: { width: 1366, height: 860 } } },
    { name: 'mobile', use: { ...devices['Pixel 7'], channel: 'chrome' } },
  ],
})
