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
  }
}
