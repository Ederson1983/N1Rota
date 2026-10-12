# ADR-0001 — Stack e versões da Sprint 01

- **Status:** aceita (resolve a pendência P01 e parte da P04 do doc. mestre §18)
- **Data:** 11/10/2026

## Contexto

As decisões D04–D06 fixaram Laravel, React e PostgreSQL sem versões. Era preciso escolher versões suportadas
e compatíveis com o ambiente Windows existente, sem alterar a configuração global da máquina.

## Decisão

| Componente | Versão | Observação |
|---|---|---|
| PHP | 8.5.8 (instalado) | Extensões `pdo_pgsql`, `pgsql`, `intl`, `sodium`, `zip`, `fileinfo` e `opcache.enable_cli` carregadas por `infra/php/n1rota.ini` via `PHP_INI_SCAN_DIR` |
| Laravel | 13.35 | Monólito modular; código de domínio em `app/Domain/{Identity,Tenancy,Finance}` |
| Laravel Sanctum | 4.3 | Modo SPA (ver ADR-0003) |
| PostgreSQL | 17.10 (`postgres:17-bookworm`) | Docker Compose do projeto, porta `127.0.0.1:54329`, volume `n1rota_pgdata` |
| Node.js | 24.18 (instalado) | Apenas ferramentas de build/teste do frontend (D10) |
| React | 19.2 + TypeScript 6.0 | Vite 8, React Router 7 |
| Qualidade | Pint 1.x, ESLint 9, Prettier 3, PHPUnit 12, Vitest 5, Playwright 1.64 | ESLint 9 (e não 10) porque `eslint-plugin-jsx-a11y` ainda não suporta o 10 |

Bibliotecas de frontend deliberadamente **não** adotadas nesta etapa: gerenciador de estado global, biblioteca
de formulários, kit de componentes e cliente HTTP. O Design System próprio (CSS Modules sobre tokens) e um
cliente `fetch` de ~150 linhas cobrem o escopo sem dependências adicionais (doc. mestre §17.3).

## Consequências

- Portas do projeto: 8000 (API), 5173 (SPA), 54329 (PostgreSQL); E2E em 8001/5174 com banco `n1rota_e2e`.
- O PostgreSQL do `rede-acolher` (porta 5432) não é afetado.
- O E2E usa o Google Chrome instalado (`channel: 'chrome'`), sem baixar navegadores.
- O servidor embutido do PHP atende uma conexão por vez; o proxy do Vite desativa keep-alive para não
  serializar requisições. Em produção o backend rodará em PHP-FPM ou equivalente (P07).
