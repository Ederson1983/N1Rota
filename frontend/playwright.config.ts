import { defineConfig, devices } from '@playwright/test'
import path from 'node:path'
import { E2E_API_PORT, E2E_WEB_PORT, E2E_WEB_URL, backendEnv } from './e2e/environment'

// O roteador do servidor embutido do Laravel usa o diretório atual como pasta pública.
const backendPublicDir = path.resolve(import.meta.dirname, '../backend/public')
const laravelRouter = '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'

/**
 * E2E com a pilha real: Laravel + PostgreSQL (banco n1rota_e2e) + React.
 * Usa o Google Chrome instalado (channel "chrome"), sem baixar navegadores.
 */
export default defineConfig({
  testDir: './e2e',
  fullyParallel: false,
  workers: 1,
  retries: 0,
  // Pilha local a frio (OPcache vazio, Vite compilando sob demanda, bcrypt):
  // as primeiras respostas podem levar alguns segundos.
  timeout: 120_000,
  expect: { timeout: 15_000 },
  reporter: [['list']],
  globalSetup: './e2e/global-setup.ts',
  use: {
    baseURL: E2E_WEB_URL,
    channel: 'chrome',
    locale: 'pt-BR',
    timezoneId: 'America/Sao_Paulo',
    trace: 'retain-on-failure',
  },
  projects: [
    { name: 'mobile', use: { ...devices['Pixel 7'], channel: 'chrome' } },
    { name: 'desktop', use: { viewport: { width: 1366, height: 860 } } },
  ],
  webServer: [
    {
      command: `php -S 127.0.0.1:${E2E_API_PORT} ${laravelRouter}`,
      cwd: backendPublicDir,
      env: backendEnv() as Record<string, string>,
      url: `http://127.0.0.1:${E2E_API_PORT}/up`,
      reuseExistingServer: false,
      timeout: 60_000,
    },
    {
      command: `npx vite --port ${E2E_WEB_PORT} --strictPort`,
      env: { N1ROTA_API_URL: `http://127.0.0.1:${E2E_API_PORT}` },
      url: E2E_WEB_URL,
      reuseExistingServer: false,
      timeout: 60_000,
    },
  ],
})
