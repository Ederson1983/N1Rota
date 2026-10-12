import react from '@vitejs/plugin-react'
import { Agent } from 'node:http'
import { defineConfig } from 'vitest/config'

/**
 * Em desenvolvimento, o Vite atua como proxy da API Laravel: o navegador vê
 * uma única origem (localhost:5173), o que mantém os cookies de sessão
 * same-site e dispensa CORS aberto (doc. mestre §7.2).
 */
const API_TARGET = process.env.N1ROTA_API_URL ?? 'http://127.0.0.1:8000'

/**
 * Cada worker do pool (scripts/api-pool.mjs) é um php -S de conexão única;
 * o proxy abre uma conexão nova por requisição para não reter workers.
 */
const apiAgent = new Agent({ keepAlive: false })

export default defineConfig({
  plugins: [react()],
  server: {
    port: 5173,
    strictPort: true,
    proxy: {
      '/api': { target: API_TARGET, changeOrigin: false, agent: apiAgent },
      '/sanctum': { target: API_TARGET, changeOrigin: false, agent: apiAgent },
    },
  },
  preview: {
    port: 4173,
    strictPort: true,
  },
  test: {
    environment: 'jsdom',
    setupFiles: ['./src/test/setup.ts'],
    include: ['src/**/*.test.{ts,tsx}'],
    css: { modules: { classNameStrategy: 'non-scoped' } },
  },
})
