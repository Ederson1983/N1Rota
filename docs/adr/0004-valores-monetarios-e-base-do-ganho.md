# ADR-0004 — Valores monetários exatos e base do ganho (líquido/bruto)

- **Status:** aceita
- **Data:** 11/10/2026

## Contexto

O Rota Livre usa `Number` (float) em todos os cálculos e rotula o ganho como "Valor líquido", enquanto a
Régua do Dia aplica `/(1 − taxa)` sobre a meta (auditoria L01 e L16).

## Decisão

- Dinheiro em `NUMERIC(18,2)`, km em `NUMERIC(12,3)`, tempo em minutos inteiros.
- Valores trafegam na API como **string decimal** (`"187.35"`); somas ocorrem no PostgreSQL ou com bcmath
  (`App\Domain\Finance\Money`). O frontend apenas formata para exibição.
- Cada ganho registra `amount_basis` (`net` padrão, preservando o legado, ou `gross`). Indicadores expõem
  totais por base separadamente. A fórmula da Régua do Dia será definida sobre essa informação, após
  homologação numérica com os cenários de `docs/legacy-audit.md` §6.
- Datas civis (`work_date`) usam o fuso do tenant (`America/Sao_Paulo` por padrão), corrigindo L02.
