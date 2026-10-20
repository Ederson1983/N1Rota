import { defineConfig, devices } from '@playwright/test'
import { fileURLToPath } from 'node:url'

/** UI isolada: builds locais e API interceptada; não inicia Laravel nem PostgreSQL. */
const siteServer = fileURLToPath(
  new URL('../../Nissitech-Site/tests/e2e/serve-dist.mjs', import.meta.url),
)

export default defineConfig({
  testDir: './e2e-auth-ui',
  fullyParallel: true,
  workers: 3,
  retries: 0,
  timeout: 90_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['json', { outputFile: '../test-results/auth-ui/results.json' }]],
  outputDir: '../test-results/auth-ui/artifacts',
  use: {
    baseURL: 'http://127.0.0.1:4184',
    channel: 'chrome',
    locale: 'pt-BR',
    timezoneId: 'America/Sao_Paulo',
    reducedMotion: 'reduce',
    serviceWorkers: 'block',
    trace: 'retain-on-failure',
  },
  projects: [320, 360, 375, 390, 414, 430, 768, 1024, 1366, 1920].map((width) => ({
    name: `width-${width}`,
    use: {
      ...(width <= 430 ? devices['Pixel 7'] : {}),
      channel: 'chrome',
      viewport: { width, height: width <= 430 ? 844 : 900 },
      hasTouch: true,
    },
  })),
  webServer: [
    {
      command: 'npx vite preview --host 127.0.0.1 --port 4184 --strictPort',
      url: 'http://127.0.0.1:4184/entrar',
      reuseExistingServer: false,
    },
    {
      command: `node "${siteServer}" 4334`,
      url: 'http://127.0.0.1:4334/',
      reuseExistingServer: false,
    },
  ],
})
