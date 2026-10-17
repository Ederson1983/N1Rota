# ADR-0010 — Funil comercial: contratação antes da conta, ativação após pagamento

Status: aceita (Sprint 06). **Gateway real, Meta e Google ainda não ativos.**

## Decisão

- **Jornada:** página de vendas (Astro) → `/contratar` (nome e e-mail) → checkout hospedado do provedor →
  webhook confirma → conta, tenant e assinatura criados → e-mail com link de ativação → senha → perfil de
  veículo → Dashboard.
- **Schema `sales`:**
  - `leads`: um registro por e-mail.
  - `checkout_intents`: `public_id` aleatório de 32 caracteres, plano, atribuição saneada e consentimento.
  - `checkout_sessions`: uma por tentativa no provedor.
  - `activation_tokens`: só o hash SHA-256.
  - `funnel_events`: o id é o Event ID compartilhado com Pixel/Conversions API.
  - `conversion_dispatches`: uma linha por evento e plataforma.
  - Nada aqui é dado de tenant; os lançamentos dos motoristas seguem sob RLS.
- **Autoridade comercial no servidor:** valor, moeda e período vêm do plano cadastrado. O navegador só
  escolhe o código do plano. Planos `is_test` nunca são oferecidos fora de local/testing.
- **Ativação só por webhook autenticado.** O retorno do navegador apenas consulta o estado.
  - O provisionamento roda na transação do webhook, com a sessão e a intenção bloqueadas (`FOR UPDATE`).
  - A caixa idempotente (ADR-0008) evita reprocessar o mesmo evento.
  - Índices únicos garantem uma compra por intenção e por assinatura, e uma assinatura por referência no provedor.
  - Eventos posteriores ao pagamento (pendente, recusa, desistência) não regridem o estado.
- **Conta existente:** um e-mail já cadastrado precisa entrar (login) antes de contratar; nunca é associado
  só pelo e-mail digitado. Pagamento para uma conta que já tem assinatura em aberto vai para `requires_review`,
  sem criar uma segunda assinatura.
- **Primeira compra × renovação:** `purchase` (único) × `subscription_renewed`. Só Purchase vai para as
  plataformas como compra.
- **Mensuração:**
  - Tudo desligado por padrão.
  - No navegador, as tags só carregam com ID configurado e consentimento de publicidade.
  - No servidor, os envios exigem credenciais no ambiente e consentimento registrado na intenção.
  - Visualizações da página de vendas só são contadas com consentimento de medição (beacon sem IP nem cookie).
- **Provedor simulado:** `openCheckout` aponta para `/pagamento-simulado/{ref}` no SPA. O resultado vira
  webhook assinado (HMAC) pelo mesmo caminho dos reais (`ProcessWebhook`). Existe somente em local/testing.

## Dados do beacon e dos logs (o que chega, para quê, quem acessa)

| Componente | Recebe | Guarda | Para quê | Acesso |
| --- | --- | --- | --- | --- |
| Site (navegador) | escolha de cookies | `localStorage` do visitante | lembrar a escolha | só o navegador |
| Botão "Assinar" (site → `/contratar`) | `plano` sempre; UTMs e `lp` só com medição; `gclid`/`gbraid`/`wbraid`/`fbclid` só com publicidade | — | atribuição da campanha | — |
| `POST /api/v1/sales/beacon` | evento, página, UTMs (só com medição) | `sales.funnel_events`: evento, página, UTMs saneadas (sem IP, navegador ou identificador) | contagem de visitas da página de vendas | painel (Funil), sem dado individual |
| Limitador do beacon e do funil | IP da requisição | cache em banco: **HMAC** do IP com `APP_KEY`, vence com a janela (1 min a 1 h) e é removido pelo `n1rota:cache:prune-expired` (de hora em hora) | conter abuso | aplicação |
| Caddy (borda) | IP, navegador, URL | log JSON no Docker (10 MB × 5): IP truncado (/24, /48), sem navegador, `Referer` nem query; `Cookie`/`Authorization` omitidos pelo Caddy | diagnóstico e abuso por rede | root da VPS |
| nginx do N1Rota | requisição vinda do Caddy | log mínimo: hora, método, caminho sem query, status, bytes, duração | diagnóstico | root da VPS |
| PHP-FPM | requisição vinda do nginx | formato padrão: IP **interno** do nginx, método, caminho sem query, status | diagnóstico | root da VPS |
| Laravel | — | `stderr`, nível `warning`; não registra corpo de requisição | erros | root da VPS |

Fora do beacon, guardam IP por decisão de segurança: a auditoria do painel (`core.admin_audit_log`) e os
pedidos de privacidade (evidência do pedido). O aceite de termos guarda só o HMAC do IP.

Não verificável pelo repositório: o comportamento efetivo na VPS (logs do Docker, rotação, quem tem
acesso root) e os logs de provedores externos (Hostinger, Google, Meta).

## Para um gateway real

Implementar `PaymentGateway::openCheckout` e `parseWebhook` (com `checkoutReference` no primeiro pagamento)
e registrar o provedor em `config('n1rota.billing.providers')`. O funil, o provisionamento e as métricas não mudam.

## Pendente

Gateway e preços reais, política de reembolso de pagamento em duplicidade, revisão jurídica do
consentimento e da política de privacidade, credenciais de Meta e Google, prazos definitivos de retenção.
