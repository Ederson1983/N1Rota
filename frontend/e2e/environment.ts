import path from 'node:path'

/** Instâncias dedicadas ao E2E, em portas distintas do ambiente de desenvolvimento. */
export const E2E_DATABASE = 'n1rota_e2e'
export const E2E_API_PORT = 8001
/** Portas internas dos workers PHP do pool (8110–8113). */
export const E2E_API_WORKERS_BASE_PORT = 8110
export const E2E_WEB_PORT = 5174
export const E2E_WEB_URL = `http://localhost:${E2E_WEB_PORT}`

const PHP_INI_SCAN_DIR = path.resolve(import.meta.dirname, '../../infra/php')

export function backendEnv(): NodeJS.ProcessEnv {
  return {
    ...process.env,
    PHP_INI_SCAN_DIR,
    APP_URL: `http://localhost:${E2E_API_PORT}`,
    // Links dos e-mails (confirmação, redefinição) apontam para o SPA do E2E.
    FRONTEND_URL: E2E_WEB_URL,
    DB_DATABASE: E2E_DATABASE,
    SANCTUM_STATEFUL_DOMAINS: `localhost:${E2E_WEB_PORT}`,
    // Sem limitação de cadastro por IP: o E2E cria várias contas a partir do mesmo host.
    N1ROTA_REGISTRATIONS_PER_HOUR: '1000',
    // Como no PHPUnit: hash barato no banco descartável do E2E (cadastro e login sob carga).
    BCRYPT_ROUNDS: '4',
    // E-mails vão para a fila em produção (worker); no E2E não há worker: entrega imediata.
    QUEUE_CONNECTION: 'sync',
    // Contas de teste usam domínios fictícios: sem checagem de MX no E2E.
    N1ROTA_CHECK_EMAIL_DOMAIN: 'false',
    // Funil comercial (Sprint 06): provedor SIMULADO, sem dinheiro real.
    N1ROTA_BILLING_GATEWAY: 'simulated',
    N1ROTA_BILLING_SIMULATED_WEBHOOK_SECRET: 'segredo-do-e2e',
    N1ROTA_SALES_DEFAULT_PLAN: 'teste-mensal',
    N1ROTA_SALES_INTENTS_PER_HOUR: '1000',
    N1ROTA_SALES_CHECKOUTS_PER_MINUTE: '1000',
  }
}
