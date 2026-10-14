import { execFileSync } from 'node:child_process'
import path from 'node:path'
import { E2E_DATABASE, backendEnv } from './environment'

/**
 * Prepara um banco exclusivo para o E2E (n1rota_e2e), recriado a cada
 * execução. O banco de desenvolvimento (n1rota) nunca é tocado.
 */
export default function globalSetup(): void {
  const exists = execFileSync(
    'docker',
    [
      'exec',
      'n1rota_postgres',
      'psql',
      '-U',
      'n1rota',
      '-d',
      'n1rota',
      '-Atc',
      `SELECT 1 FROM pg_database WHERE datname = '${E2E_DATABASE}'`,
    ],
    { encoding: 'utf8' },
  ).trim()

  if (exists !== '1') {
    execFileSync('docker', [
      'exec',
      'n1rota_postgres',
      'psql',
      '-U',
      'n1rota',
      '-d',
      'n1rota',
      '-c',
      `CREATE DATABASE ${E2E_DATABASE} OWNER n1rota`,
    ])
  }

  execFileSync(
    'php',
    ['artisan', 'migrate:fresh', '--database=pgsql_migrations', '--force', '--no-interaction'],
    {
      cwd: path.resolve(import.meta.dirname, '../../backend'),
      env: backendEnv(),
      stdio: 'inherit',
    },
  )

  // Plano fictício de testes (o sistema não define preços reais).
  execFileSync(
    'php',
    [
      'artisan',
      'n1rota:billing:plan',
      'teste-mensal',
      'Plano de teste (simulado)',
      '29.90',
      'month',
      '--status=active',
      '--test',
    ],
    {
      cwd: path.resolve(import.meta.dirname, '../../backend'),
      env: backendEnv(),
      stdio: 'inherit',
    },
  )
}
