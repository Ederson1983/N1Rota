import { defineConfig, devices } from '@playwright/test'
import baseConfig from './playwright.config'

/**
 * Compatibilidade entre navegadores (motores reais do Playwright, não
 * aparelhos físicos): WebKit = Safari do iPhone e do Mac, Firefox e Edge.
 * O Chrome (Android e desktop) é coberto pela configuração principal.
 *   npx playwright test -c playwright.compat.config.ts
 */
export default defineConfig({
  ...baseConfig,
  testMatch: ['sprint061.spec.ts', 'sprint01.spec.ts'],
  grep: /motorista gera o PDF|motorista registra ganhos/,
  // Sem o canal "chrome" da configuração principal: cada projeto usa o próprio motor.
  use: { ...baseConfig.use, channel: undefined },
  projects: [
    { name: 'mobile-webkit-iphone', use: { ...devices['iPhone 13'] } },
    {
      name: 'desktop-webkit-safari',
      use: { ...devices['Desktop Safari'], viewport: { width: 1366, height: 860 } },
    },
    {
      name: 'desktop-firefox',
      use: { ...devices['Desktop Firefox'], viewport: { width: 1366, height: 860 } },
    },
    { name: 'desktop-edge', use: { channel: 'msedge', viewport: { width: 1366, height: 860 } } },
  ],
})
