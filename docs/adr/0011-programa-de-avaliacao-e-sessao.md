# ADR-0011 — Programa de Avaliação e política de sessão

## Contexto

O proprietário decidiu: (1) 30 minutos de inatividade encerram a autenticação em todos os casos;
(2) até 5 contas reais, já cadastradas e com e-mail confirmado, podem receber acesso experimental de
15 ou 30 dias, sem cobrança, sem renovação e sem conversão automática em assinatura, e registrar
avaliações do produto.

## Decisão — sessão

- `EnforceIdleTimeout` guarda na sessão (servidor) a hora da última atividade real, para o app (`web`)
  e o painel (`admin`). Vencidos `n1rota.auth.idle_minutes` (30), a sessão é invalidada e a resposta é
  401 `session_expired`. Requisições automáticas do SPA enviam `X-N1Rota-Passive: 1` e não renovam o
  prazo. `SESSION_LIFETIME` é só o teto da sessão do Laravel.
- Sem "manter conectado": um cookie de lembrança reautenticaria depois da expiração, o que a política
  proíbe. O login usa `autocomplete="username"`/`current-password` (gerenciadores de senha) e informa
  a regra. Saída ou expiração em uma aba encerram as demais (`storage` com um marcador, sem credenciais).

## Decisão — Programa de Avaliação

- Schema `evaluation` (RLS por tenant): `grants` (concessões) e `feedback` (avaliações, somente
  inclusão; cada envio é uma versão). O runtime só lê concessões e só insere avaliações.
- Concessão e revogação pelas funções `admin.grant_evaluation`/`admin.revoke_evaluation`
  (SECURITY DEFINER), sob `pg_advisory_xact_lock`: conta existente, ativa e com e-mail confirmado;
  sem acesso em vigor; sem assinatura paga com acesso; vagas (`n1rota.evaluation.max_active`, 5).
  O instante vem da aplicação (uma só referência de tempo). Concessão e auditoria na mesma transação.
- Acesso: `SubscriptionAccess::evaluate()` trata uma concessão em vigor como mais uma fonte de acesso
  completo (motivo `evaluation_active`), pela data — sem depender do scheduler. Assinatura ativa
  prevalece; nada é criado em `billing.*` (sem cobrança, sem MRR, sem conciliação).
- Avaliação final: aceita até `feedback_grace_days` (7) após o fim, sem reativar o acesso.
- Exclusão de conta: avaliações apagadas (`evaluation.erase_tenant_feedback`); o registro da
  concessão permanece com a identidade anonimizada.
- Permissão `manage_evaluations` (gestor e proprietário); consulta para todos os papéis do painel.

## Pendente (decisão de negócio)

Com `N1ROTA_BILLING_ENFORCE=false` (produção hoje), todas as contas têm acesso completo e a concessão
não muda o acesso; a expiração só bloqueia gravações com a cobrança habilitada.

## Ampliação aprovada — licenças gratuitas de cortesia

- O mesmo programa e a mesma tabela `evaluation.grants` passam a distinguir `evaluation`
  (15/30 dias) de `courtesy` (6/12 meses ou prazo indeterminado, com `ends_at` nulo).
  As cortesias não ocupam as cinco vagas de avaliação e não exigem feedback.
- Gestor e proprietário podem conceder individualmente, renovar, alterar e revogar pelo
  painel existente. Motivo obrigatório e auditoria ficam na mesma transação da operação.
  Não há concessão automática para contas existentes.
- Renovar soma o prazo ao término atual; alterar recalcula o término desde o início ou
  remove o prazo. Ambas exigem licença em vigor. Após o encerramento, uma nova concessão
  preserva o histórico anterior. Nenhuma operação cria assinatura ou cobrança no Asaas.
- Cortesia exige conta ativa, e-mail confirmado e nenhuma assinatura em aberto. A contratação
  paga é recusada durante a cortesia, sob a mesma trava das concessões. Encerrada a licença,
  os dados permanecem disponíveis para consulta/exportação e a contratação volta a ser possível
  quando comercialmente habilitada; não há conversão automática.
- A migration `2026_10_23_000100_add_courtesy_licenses_to_evaluation` preserva os contratos das
  funções `admin.evaluation_find_account` e `admin.evaluation_grants`; as consultas `license_*`
  acrescentam os campos novos. O rollback preserva avaliações e recusa prosseguir se houver
  qualquer cortesia registrada, inclusive encerrada, para não perder dados.

## Autorização de cobrança real

`N1ROTA_BILLING_CHARGES_ENABLED=false` é o padrão e independe de `N1ROTA_BILLING_ENFORCE`.
Sem autorização explícita, o servidor não oferece contratação real e o cliente Asaas bloqueia
POST/PUT de produção antes do envio HTTP, inclusive quando chamado diretamente. O sandbox segue
disponível. Webhooks, consultas e DELETE continuam disponíveis para tratar operações anteriores.
O bloqueio de POST/PUT também abrange estorno e cancelamento agendado; operações reais exigem uma
decisão comercial específica. Nenhuma credencial nem configuração de produção é alterada por código.

As migrations comerciais `2026_10_22_000100` e de cortesia `2026_10_23_000100` devem acompanhar
o código correspondente. A migration de cortesia precisa preceder o atendimento pelo código novo,
que consulta a coluna `kind`; código e frontend devem ser publicados de forma coordenada. Aplicação
e rollback são verificados exclusivamente no banco de testes, nunca na produção sem autorização.
