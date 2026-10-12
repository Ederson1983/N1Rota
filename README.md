# N1Rota

Micro SaaS financeiro para motoristas de aplicativo — Nissitech. Evolução web do Rota Livre desktop.

> Estado: **Sprint 03** — os 13 módulos do Rota Livre operacionais (React + Laravel + PostgreSQL).
> Pendência crítica antes de produção: RLS no PostgreSQL ([ADR-0006](docs/adr/0006-modulos-f2-f4-e-regua-estruturada.md)).

## Estrutura

| Pasta | Conteúdo |
|---|---|
| `backend/` | API Laravel 13 (`app/Domain/{Identity,Tenancy,Finance,Vehicle}`) |
| `frontend/` | SPA React 19 + TypeScript (Vite) |
| `infra/` | Docker Compose do PostgreSQL e `php/n1rota.ini` (extensões PHP locais) |
| `docs/` | Auditoria do legado, ADRs, Design System, contrato da API, evidências |
| `scripts/` | `setup.ps1` (preparação inicial) |
| `legacy/rota-livre/` | Código original preservado — **somente referência, não executar** |

## Pré-requisitos

PHP 8.5, Composer (`C:\ProgramData\ComposerSetup\bin\composer.phar`), Node.js 24, Docker Desktop, Git e
Google Chrome (para os testes E2E). Nenhuma alteração no `php.ini` global é necessária: as extensões do
projeto são carregadas por `PHP_INI_SCAN_DIR=infra/php`.

## Primeira execução

```powershell
powershell -ExecutionPolicy Bypass -File scripts/setup.ps1
```

O script cria `infra/.env` e `backend/.env` com senha local aleatória, sobe o PostgreSQL
(`127.0.0.1:54329`), instala as dependências e aplica as migrations. Opcionalmente, crie a conta de
demonstração: `php artisan db:seed` (em `backend/`, somente ambiente local).

## Rodando pelo VS Code

Abra a pasta `C:\dev\N1Rota`. Os terminais integrados já recebem `PHP_INI_SCAN_DIR`
(`.vscode/settings.json`).

**Terminal → Run Task → `N1Rota: iniciar tudo`** inicia o banco, a API (`http://127.0.0.1:8000`) e o
frontend (**http://localhost:5173**, o endereço que deve ser aberto no navegador).

Manualmente, em três terminais:

```powershell
docker compose -f infra/docker-compose.yml --env-file infra/.env up -d
cd backend;  php artisan serve --host=127.0.0.1 --port=8000
cd frontend; npm run dev
```

## Testes e qualidade

| Comando | Onde | O que cobre |
|---|---|---|
| `php artisan test` | `backend/` | Unitários + integração com PostgreSQL real (`n1rota_test`) |
| `vendor/bin/pint --test` | `backend/` | Estilo PSR-12/Laravel |
| `npm test` | `frontend/` | Vitest + Testing Library |
| `npm run lint` · `npm run typecheck` · `npm run format:check` | `frontend/` | ESLint (inclui jsx-a11y), TypeScript, Prettier |
| `npm run test:e2e` | `frontend/` | Playwright com a pilha real (banco `n1rota_e2e`, portas 8001/5174), celular e desktop; capturas em `docs/evidence/` |

A suíte do backend recusa-se a rodar contra bancos cujo nome não termine em `_test`.

## Segurança e dados

- Sessão por cookie HttpOnly (Sanctum SPA), CSRF, nenhum token no navegador.
- Tenant resolvido sempre no servidor; isolamento em várias camadas (ADR-0002).
- `.env` e `infra/.env` não são versionados.

## Documentação

- [Auditoria do Rota Livre](docs/legacy-audit.md) — fórmulas, inconsistências e cenários de referência
- [ADRs](docs/adr) — decisões técnicas da Sprint 01
- [Design System](docs/design-system.md) · [API v1](docs/api-v1.md)
