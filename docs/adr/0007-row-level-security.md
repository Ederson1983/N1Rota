# ADR-0007 — Row-Level Security no PostgreSQL

Status: aceita (Sprint 04). Encerra a pendência de RLS das ADR-0002 e ADR-0006.

## Decisão

- **Duas identidades.** `pgsql_migrations` (`DB_MIGRATION_*`) é dona do schema e só roda migrate,
  seed e provisionamento (o `AppServiceProvider` troca a conexão padrão nesses comandos). `pgsql`
  (`DB_USERNAME`, padrão `n1rota_app`) é a de runtime: `NOSUPERUSER NOBYPASSRLS`, não é dona de
  nenhum objeto e tem apenas DML. `n1rota:db:provision-runtime-role` cria ou ajusta a role e sempre
  remove esses atributos.
- **Políticas.** Toda tabela com `tenant_id` em `finance`, `vehicle` e `billing` recebe `ENABLE` +
  `FORCE ROW LEVEL SECURITY` e a política `tenant_isolation`
  (`USING` / `WITH CHECK tenant_id = current_setting('app.tenant_id')`). Sem o parâmetro, nenhuma
  linha é visível nem gravável.
- **Contexto transacional.** `TenantTransaction` abre uma transação e aplica
  `set_config('app.tenant_id', …, true)`. O valor morre no commit ou no rollback, então conexões
  reutilizadas (workers, pooling em modo transação) não herdam tenant. O middleware `tenant` envolve
  a requisição inteira, e respostas de erro desfazem as gravações. Jobs e comandos usam
  `TenantTransaction::runAs`.
- **Camadas mantidas.** As Policies do Laravel, o `TenantScope` fail-closed e as FKs compostas
  continuam valendo. O RLS é a última barreira.

## Fora do RLS

`core.users`, `core.tenants` e `core.tenant_memberships` são lidos antes de o tenant existir
(login, resolução do vínculo). Eles ficam protegidos pela aplicação (`TenantResolver`, Policies).

## Verificação

- `php artisan n1rota:db:verify-rls`: atributos da role, posse de objetos e políticas.
- `tests/Feature/Tenancy/RowLevelSecurityTest.php`: SQL direto com a role de runtime.
- Toda a suíte roda com a role de runtime.
