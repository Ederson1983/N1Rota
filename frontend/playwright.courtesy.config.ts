import { defineConfig } from '@playwright/test'

/** UI isolada: respostas mockadas; sem Laravel, banco ou global setup. */
export default defineConfig({
  testDir: './e2e-ui',
  workers: 1,
  timeout: 60_000,
  reporter: [['list']],
  use: {
    baseURL: 'http://127.0.0.1:5188',
    channel: 'chrome',
    locale: 'pt-BR',
    timezoneId: 'America/Sao_Paulo',
  },
  projects: [
    { name: 'mobile', use: { viewport: { width: 390, height: 844 } } },
    { name: 'desktop', use: { viewport: { width: 1366, height: 860 } } },
  ],
  webServer: process.env.N1ROTA_UI_EXTERNAL_SERVER
    ? undefined
    : {
        command: 'node node_modules/vite/bin/vite.js --host 127.0.0.1 --port 5188 --strictPort',
        url: 'http://127.0.0.1:5188',
        reuseExistingServer: false,
        timeout: 60_000,
      },
})
