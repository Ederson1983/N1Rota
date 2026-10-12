# ADR-0005 — Parâmetros da Régua e metas versionados por competência

- **Status:** aceita
- **Data:** 12/10/2026

## Contexto

O doc. mestre §10.4 exige que mudanças retroativas não apaguem parâmetros históricos e §6.3 propõe
`financial_settings.effective_from` e `financial_goals` com uma linha por métrica (modelo preliminar).
O Rota Livre guardava um único objeto `regua`/`metas` por perfil, sobrescrito a cada alteração.

## Decisão

- `finance.financial_settings` e `finance.financial_goals`: **uma linha por perfil e competência**
  (`effective_from` = 1º dia do mês, CHECK no banco, unicidade `(tenant_id, profile_id, effective_from)`).
  A linha vigente para um mês é a de maior `effective_from` ≤ início do mês. Salvar um mês cria/substitui
  apenas aquela versão.
- Metas como **colunas tipadas** (`monthly_received`, `monthly_rides`…), e não linha por métrica: cada
  métrica tem tipo e escala próprios (R$, km com 3 casas, inteiros) garantidos pelo banco; o conjunto é
  fixo e espelha o formulário do Rota Livre. `NULL` = meta não definida.
- Meses futuros são recusados (422) em todas as rotas de competência.
- Custos do veículo, despesas pessoais e parcelas são, nesta fase, **estimativas mensais** em
  `financial_settings`, substituídas pelos módulos M06–M10.
- Dados do motorista comuns aos dois perfis (cidade, plataformas, fuso) ficam em `core.tenants`;
  `platforms` em JSONB com CHECK de array (lista curta e fechada, validada na aplicação).

## Consequências

- Histórico preservado e auditável por mês; owner e renter nunca compartilham linhas (FK composta).
- Uma nova métrica de meta exige migration (aceitável: o catálogo é do produto, não do usuário).
