# ADR-0012 — Integração com a Nissitech Central (v6.3)

- **Situação:** aceita na branch `feat/integracao-central` (07/11/2026). Ativar em produção depende
  de autorização própria, de URL pública da Central e de credencial emitida por ela.
- **Referência:** projeto "Nissitech Central — Projeto Integrado v6.3", §§53–62; contrato HTTP na
  Central em `docs/central/produtos.md` e `docs/central/suporte-integrado.md` (repositório Nissitech-Site).

## Contexto

A Central consolida assinaturas, cobranças e recebimentos dos produtos e coordena o suporte. O
N1Rota continua dono do cliente, da assinatura, da cobrança, do acesso e do protocolo de suporte.
A Central não escreve nesses dados: recebe fatos e devolve só o andamento do atendimento.

## Decisão

1. **Outbox transacional.** `integration.central_outbox` recebe o evento **na mesma transação** do
   fato: observadores de `billing.subscriptions` e `billing.payment_transactions` e as ações de
   suporte. A versão do agregado (`integration.central_aggregates`) cresce por registro publicado.
   Um rollback do fato desfaz o evento.
2. **Despacho fora da transação.** `n1rota:central:dispatch` (agendado a cada minuto **só com
   `N1ROTA_CENTRAL_SCHEDULED_DISPATCH=true`**, ativação explícita depois do piloto; sem ela os eventos
   ficam na outbox e o despacho é manual, com recorte `--event`/`--aggregate`):
   - reivindica um lote com `claim_token` + lease;
   - envia ao endpoint `POST {N1ROTA_CENTRAL_URL}/api/v1/integrations/products/n1rota/events`, assinado com
     `X-Nissitech-Key-Id`, `X-Nissitech-Timestamp` e `X-Nissitech-Signature: sha256=HMAC(segredo, ts + "." + corpo)`.

   O desfecho segue a resposta:

   | Resposta | Desfecho |
   |---|---|
   | 202/200 | entregue |
   | 409/422 | falha visível |
   | demais, ou timeout | nova tentativa com backoff |

   Lease vencido volta à fila. A Central deduplica por `event_id`. Central fora do ar nunca desfaz
   nem bloqueia a operação do produto.
3. **Pagamento sem taxa inventada.** `payment.confirmed` leva `gross` e omite `fee`/`net` quando o
   provedor não os informou; a Central registra "taxa desconhecida" em vez de zero.
4. **Carga inicial explícita.** `n1rota:central:backfill --confirm` publica, com `backfill: true` e os
   mesmos ids, as assinaturas, as cobranças, os pagamentos confirmados (`payment.confirmed`) e, para
   cobrança reembolsada, o reembolso (`payment.refunded`) — os mesmos corpos dos eventos ao vivo
   (`BillingEventsObserver::paymentPayload/refundPayload`), logo a mesma identidade financeira na
   Central. Recorte: `--payment` (transação; leva a assinatura dela), `--subscription`, `--since` e
   `--until` (data do fato). `--dry-run` conta volume, período, titulares e pagamentos já entregues,
   sem gravar e sem `--confirm`.
5. **Suporte nasce no produto.**
   - `support.tickets` e `support.messages` têm RLS forçado por titular.
   - Protocolo `N1R-AAMMDD-XXXXXX`.
   - O titular abre, acompanha, responde e encerra em **Ajuda e suporte**. Pedido de contato é
     `kind = contact`.
6. **Retorno da equipe.** `POST /api/v1/integrations/central/support-updates`:
   - autenticado pela mesma credencial (HMAC, janela de 5 min);
   - deduplicado por `update_id` em `support.central_updates`: mesmo corpo responde 200; corpo
     diferente responde 409;
   - o titular é resolvido pelo protocolo (`support.tenant_for_protocol`, que devolve só o `tenant_id`);
   - o andamento só avança com versão maior: status antigo responde `stale`;
   - a mensagem da equipe é gravada uma vez (`central_message_id` único).
7. **Fila única.** O painel Nissitech (`/admin/suporte`) só consulta (funções `admin.support_*`,
   SECURITY DEFINER) e leva a "Atender na Central" (`N1ROTA_CENTRAL_ADMIN_URL/painel/produtos?protocolo=…`).
   Não há edição de atendimento no produto, para não existirem duas filas com estados divergentes.
8. **LGPD.** A exclusão de conta remove `support.messages` e `support.tickets` do titular, que entram
   em `ProcessAccountDeletion::TENANT_TABLES`. Os eventos já entregues à Central seguem a política de
   retenção dela.

## Operação: piloto, reenvio e acompanhamento

| Comando | Uso |
|---|---|
| `n1rota:central:status [--json] [--max-age=900]` | Configuração, pendentes e idade do mais antigo, em nova tentativa, falhas (com motivo), último envio entregue e pendentes por tipo, sem segredos. Código 1 com falha ou pendente mais antigo que `--max-age` |
| `n1rota:central:backfill --dry-run --payment=<id>` | Conferir o recorte antes de enfileirar |
| `n1rota:central:backfill --confirm --payment=<id>` | Carga unitária do piloto (pagamento anterior à integração) |
| `n1rota:central:dispatch --event=<event_id> …` | Enviar só os eventos do recorte |
| `n1rota:central:redeliver <event_id> --confirm` | Reenvio autorizado: o evento volta à fila com o **mesmo event_id e corpo**; o próximo despacho renova timestamp e assinatura. A Central responde `duplicate` |

Reversão: `N1ROTA_CENTRAL_SCHEDULED_DISPATCH=false` interrompe o envio (os eventos seguem gravados na
outbox, para recuperação); esvaziar `N1ROTA_CENTRAL_SECRET` ou revogar a credencial na Central
recusa as entregas (401, nova tentativa com backoff). Em nenhum caso a operação do produto para.
Roteiro completo do piloto em `docs/central/piloto-n1rota.md` (Nissitech-Site).

## Configuração

`N1ROTA_CENTRAL_URL`, `N1ROTA_CENTRAL_KEY_ID`, `N1ROTA_CENTRAL_SECRET`, `N1ROTA_CENTRAL_SCHEDULED_DISPATCH`
(padrão `false`) e `N1ROTA_CENTRAL_ADMIN_URL`; para o
acesso da equipe, `N1ROTA_CENTRAL_ISSUER` (padrão: a URL da Central), `N1ROTA_CENTRAL_OAUTH_CLIENT_ID`,
`N1ROTA_CENTRAL_OAUTH_CLIENT_SECRET` e `N1ROTA_CENTRAL_OAUTH_REDIRECT_URI` (padrão: `APP_URL` +
`/api/v1/admin/sso/callback`).
Sem URL ou credencial, a outbox acumula, o comando informa "não configurado" e nada falha. O
segredo nunca é registrado em log.

## Acesso da equipe pela Central (IAM-01)

A equipe autenticada na Central abre o painel sem segunda senha. Contrato do lado da Central em
`docs/central/identidade-federada.md` (Nissitech-Site); migration
`2026_11_08_000100_create_staff_federation`.

- **Início** `GET /api/v1/admin/sso/start?destino=/admin/...` (rota web, sessão do painel): `state`
  e `code_verifier` por tentativa, só na sessão (até 5 tentativas, 10 min); destino só interno
  (`/admin...`, sem `//`). Redireciona para `/oauth/authorize` da Central com PKCE S256 e scope
  `staff`.
- **Retorno** `GET /api/v1/admin/sso/callback`: `state` de uso único; troca do code no backend
  (`/oauth/token`) e `GET /api/v1/staff/me`; confere emissor, produto, ambiente e scope. O token de
  5 minutos não é guardado. Recusas voltam ao login com
  `?sso=state_invalid|denied|exchange_failed|account_disabled`.
- **Vínculo** (`core.staff_identities`): issuer + subject → conta do painel. Na primeira entrada a
  própria pessoa confirma e-mail e senha do painel **uma vez** (`POST /api/v1/admin/sso/link`); o
  e-mail sozinho nunca vincula e uma conta local tem um único subject por emissor. Depois, nenhuma senha.
- **Sessão federada** (`core.staff_federated_sessions`): permissões efetivas = papel local ∩
  concessão da Central (`StaffFederation::permissions`, usado em `requirePermission`, conta, perfil e
  configurações). O proprietário da Central não vira proprietário aqui.
- **Revalidação** (`RevalidateStaffFederation`, grupo autenticado do painel): a cada 60 s e antes
  de todo método que altera estado, `POST /api/v1/integrations/products/n1rota/staff/verify` com o
  HMAC da integração. Inativa → 401 `federation_ended`; Central indisponível → ação sensível
  recusada com 503 `federation_unverifiable` dentro da janela e sessão encerrada depois dela. Logout
  não depende da Central. Login por senha local não é afetado.
- **Aviso** `POST /api/v1/integrations/central/staff-events` (`staff.federation_ended`, HMAC,
  deduplicado por `event_id` em `core.staff_federation_events`): a sessão termina na próxima requisição.
- **Telas:** login com "Entrar com a Nissitech Central" (só quando configurado), "Vincular à
  Nissitech Central", indicação "pela Nissitech Central" no cabeçalho; `/admin/suporte?protocolo=`
  abre a conversa do protocolo vindo da Central.
- Sessões dos motoristas não são tocadas.
- Testes: `tests/Feature/Central/StaffFederationTest.php` (Central simulada por `Http::fake`).

## Consequências e pendências

- A conexão real entre ambientes exige a URL pública da Central e a credencial. Os testes
  (`tests/Feature/Central/CentralIntegrationTest.php`) cobrem o contrato com um servidor HTTP
  simulado; não equivalem à integração em produção.
