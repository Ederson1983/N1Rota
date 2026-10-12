# ADR-0006 — Módulos M06–M12 e Régua com dados estruturados

- **Status:** aceita
- **Data:** 12/10/2026

## Decisões

- **Régua do Dia (REG-D1..D3 homologadas):** cada componente da necessidade mensal usa o dado do módulo
  quando existe — despesas pessoais (total previsto do mês), parcelas que vencem no mês (nunca o total da
  dívida), custo do veículo (M10) ou do aluguel (M08) e DAS da competência (M11) — e, na ausência, a
  estimativa dos parâmetros. Nunca os dois. A API informa a origem (`sources`).
- **Aluguel:** custo mensal = semanal × 4,33 + combustível/dia × dias/semana × 4,33 + outros
  (o legado usava 30 dias corridos para o combustível — L10).
- **Veículo:** um por perfil de carro próprio; vida útil para depreciação editável (padrão 100.000 km,
  premissa do Rota Livre). O financiamento informado no veículo não é deduplicado automaticamente de
  Dívidas: a interface orienta a informá-lo em um só lugar.
- **MEI:** lançamentos e limite no nível do tenant (o limite vale por CNPJ); o limite anual é informado
  pelo motorista — nenhuma constante fiscal no código.
- **Resultado do mês (Dashboard e Relatórios):** usa só valores lançados — custos do trabalho
  (operacionais + manutenção + aluguel pago), despesas previstas e parcelas do mês.
- **PDF:** impressão do navegador com estilos de impressão (sem biblioteca de PDF no backend).

## Pendências mantidas

- **RLS do PostgreSQL** (P03 / ADR-0002): continua não implementado. O isolamento segue por escopo
  global fail-closed, policies, FKs compostas e testes de acesso cruzado em todos os módulos.
  **Bloqueador para produção.**
- Histórico de troca de veículo (hoje um veículo atual por perfil).
