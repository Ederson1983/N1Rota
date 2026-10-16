# N1Rota

Micro SaaS financeiro para motoristas de aplicativo — Nissitech. Evolução web do Rota Livre desktop.

> Estado: **Sprint 06.1** — 13 módulos, RLS ([ADR-0007](docs/adr/0007-row-level-security.md)), billing com
> provedor simulado ([ADR-0008](docs/adr/0008-billing.md)), painel Nissitech com gestão comercial e termos
> ([ADR-0009](docs/adr/0009-painel-administrativo-e-lgpd.md)), funil de vendas. VPS Hostinger contratada e
> preparada (Docker, rede `nissitech_edge`); **ainda sem implantação nem DNS** — ver [deploy/](deploy/README.md).
> Sem gateway de pagamento real.

## Estrutura

| Pasta | Conteúdo |
|---|---|
| `backend/` | API Laravel 13 (`app/Domain/{Identity,Tenancy,Finance,Vehicle}`) |
| `frontend/` | SPA React 19 + TypeScript (Vite) |
| `infra/` | Docker Compose do PostgreSQL e do Mailpit, `php/n1rota.ini` (extensões PHP locais) |
| `docs/` | Auditoria do legado, ADRs, Design System, contrato da API, evidências |
| `scripts/` | `setup.ps1` (preparação inicial), `api-pool.mjs` (servidor PHP concorrente de desenvolvimento) |
| `deploy/` | Produção em VPS: proxy de borda, stack Docker do N1Rota, backups e monitoramento |
| `legacy/rota-livre/` | Código original preservado — **somente referência, não executar** |

## Pré-requisitos

PHP 8.5, Composer (`C:\ProgramData\ComposerSetup\bin\composer.phar`), Node.js 24, Docker Desktop, Git e
Google Chrome (para os testes E2E). Nenhuma alteração no `php.ini` global é necessária: as extensões do
projeto são carregadas por `PHP_INI_SCAN_DIR=infra/php`.

## Primeira execução

```powershell
powershell -ExecutionPolicy Bypass -File scripts/setup.ps1
```

O script cria `infra/.env` e `backend/.env` com senhas locais aleatórias (identidade de migrations e
identidade de runtime separadas), sobe o PostgreSQL (`127.0.0.1:54329`) e o Mailpit, instala as
dependências, aplica as migrations, provisiona a role de runtime e verifica o RLS. Opcionalmente, crie a
conta de demonstração: `php artisan db:seed` (em `backend/`, somente local; a senha é exibida ao final).

E-mails locais (confirmação, redefinição de senha) ficam no Mailpit do projeto: **http://127.0.0.1:54326**.

## Rodando pelo VS Code

Abra a pasta `C:\dev\N1Rota`. Os terminais integrados já recebem `PHP_INI_SCAN_DIR`
(`.vscode/settings.json`).

**Terminal → Run Task → `N1Rota: iniciar tudo`** inicia o banco, a API (`http://127.0.0.1:8000`, pool de
4 workers PHP) e o frontend (**http://localhost:5173**, o endereço que deve ser aberto no navegador).

Manualmente, em três terminais:

```powershell
docker compose -f infra/docker-compose.yml --env-file infra/.env up -d
node scripts/api-pool.mjs --port 8000 --workers 4 --base-port 8100
cd frontend; npm run dev
```

## Testes e qualidade

| Comando | Onde | O que cobre |
|---|---|---|
| `php artisan test` | `backend/` | Unitários + integração com PostgreSQL real (`n1rota_test`) |
| `vendor/bin/pint --test` | `backend/` | Estilo PSR-12/Laravel |
| `npm test` | `frontend/` | Vitest + Testing Library |
| `npm run lint` · `npm run typecheck` · `npm run format:check` | `frontend/` | ESLint (inclui jsx-a11y), TypeScript, Prettier |
| `npm run test:e2e` | `frontend/` | Playwright com a pilha real (banco `n1rota_e2e`, pool PHP em 8001, Vite em 5174, Mailpit), celular e desktop; capturas em `docs/evidence/` |

A suíte do backend recusa-se a rodar contra bancos cujo nome não termine em `_test`.

## Segurança e dados

- Sessão por cookie HttpOnly (Sanctum SPA), CSRF, nenhum token no navegador.
- Tenant resolvido sempre no servidor; isolamento em várias camadas (ADR-0002), incluindo RLS forçado no
  PostgreSQL para a role de runtime (`php artisan n1rota:db:verify-rls`).
- `.env` e `infra/.env` não são versionados; modelos em `backend/.env.{staging,production}.example`,
  validados por `php artisan n1rota:env:check`.
- Painel Nissitech em `/admin`: `php artisan n1rota:admin:create <email> <nome> --role=viewer|manager`
  (senha aleatória exibida uma vez).
- LGPD: exportação e exclusão em *Meu perfil*; `n1rota:privacy:process-deletions` só apaga com retenção
  configurada.
- Billing: `n1rota:billing:plan` cadastra planos (valores informados pela operação);
  `n1rota:billing:simulate` envia webhooks do provedor **simulado** (somente local, sem pagamentos reais).

## Documentação

- [Auditoria do Rota Livre](docs/legacy-audit.md) — fórmulas, inconsistências e cenários de referência
- [ADRs](docs/adr) — decisões técnicas da Sprint 01
- [Design System](docs/design-system.md) · [API v1](docs/api-v1.md)
