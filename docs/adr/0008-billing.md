# ADR-0008 — Billing: assinaturas, webhooks e acesso

Status: aceita (Sprint 04). **Nenhum gateway real integrado.**

## Decisão

- **Schema `billing`**: `plans`, `subscriptions`, `subscription_events` (histórico append-only),
  `payment_transactions` e `payment_events` (caixa de entrada de webhooks). As três tabelas do tenant
  ficam sob RLS forçado (ADR-0007).
- **Máquina de estados** (`SubscriptionStatus`): `pending → active ⇄ past_due → suspended`, com
  `canceled` e `expired` terminais. As transições vêm do provedor. O N1Rota não aplica timer de
  tolerância nem cancelamento automático.
- **Webhooks** (`POST /api/v1/billing/webhooks/{provider}`):
  - Primeiro, a assinatura do provedor é autenticada. Sem ela, nada é gravado.
  - Idempotência por `(provider, external_event_id)`. O evento fica bloqueado durante o
    processamento.
  - Proteção contra eventos fora de ordem por `last_provider_event_at`.
  - O tenant é resolvido por uma função `SECURITY DEFINER` estreita, e a escrita roda sob o RLS
    desse tenant.
- **Privilégios mínimos** do runtime:
  - Em `billing.payment_events`, não lê o payload bruto (grant por coluna).
  - Em `subscription_events`, não tem `UPDATE` nem `DELETE`.
  - Em `plans`, não grava.
- **Gateway** (`PaymentGateway`): o único provedor é o `SimulatedGateway`. Ele só existe em
  local/testing com `N1ROTA_BILLING_GATEWAY=simulated`, recusa-se a existir em outros ambientes e
  marca tudo como `is_simulated`.
- **Acesso** (`SubscriptionAccess`):
  - Acesso completo exige assinatura `active` dentro da vigência informada pelo provedor.
  - Fora disso, o acesso é de leitura. O titular mantém consulta, exportação, correção
    (`PUT /account`) e exclusão dos próprios dados.
  - Com `N1ROTA_BILLING_ENFORCE=false` (padrão até o lançamento), todos têm acesso completo.

## Pendências comerciais (não decididas, não implementadas)

Preços e planos (cadastrados por `n1rota:billing:plan`, sem valores no código), escolha do gateway
real, prazo de tolerância, política de cancelamento e reembolso, emissão fiscal.
