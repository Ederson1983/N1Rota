# ADR-0002 — Isolamento Multi-Tenant na Sprint 01

- **Status:** aceita; RLS adiado (pendência P03 mantida)
- **Data:** 11/10/2026

## Contexto

D07/D08 exigem banco compartilhado com `tenant_id`. O doc. mestre §5.2 prevê defesa em profundidade e
recomenda avaliar Row-Level Security (RLS) como camada adicional.

## Decisão

Camadas implementadas:

1. **Autenticação** por sessão (ADR-0003).
2. **Resolução do tenant no servidor** (`TenantResolver` + middleware `ResolveTenantContext`): o tenant vem
   do vínculo ativo do usuário. Valores enviados pelo navegador (`tenant_id` em payload, query ou header,
   ou sessão apontando para outro tenant) são ignorados ou rejeitados com 422.
3. **Contexto por requisição** (`TenantContext`, binding `scoped`), limpo ao final de cada requisição.
4. **Escopo global fail-closed** (`BelongsToTenant`/`TenantScope`): consulta sem contexto lança exceção em
   vez de retornar dados de todos os tenants; `tenant_id` é preenchido pelo contexto e é imutável.
5. **Autorização por recurso** (Policies) validando vínculo ativo, titularidade e tenant do registro.
6. **Integridade no banco**: FK composta `(tenant_id, profile_id) → driver_profiles(tenant_id, id)`,
   unicidade `(tenant_id, profile_type)` e CHECKs de domínio.
7. **Respostas 404** para recursos de outro tenant (não revelam existência) e scoped bindings
   (`/profiles/{profile}/earnings/{earning}`).

**RLS não foi ativado nesta sprint.** Ativá-lo corretamente exige separar o papel dono das migrations do
papel de runtime (sem `BYPASSRLS`, com `FORCE ROW LEVEL SECURITY`), definir o contexto por transação
(`SET LOCAL`) compatível com pooling e duplicar a suíte de testes sob o papel restrito. Fazer isso pela
metade daria falsa sensação de segurança.

## Consequências

- Isolamento comprovado por 30+ testes automatizados (BOLA/IDOR, escrita cruzada, FK composta, sessão
  forjada) e pelo E2E com dois motoristas reais.
- Próximo passo de P03: papel `n1rota_app`, políticas `USING/WITH CHECK (tenant_id = current_setting(...))`
  em `finance.*`, e testes executados sob esse papel.
