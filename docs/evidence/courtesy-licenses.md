# Continuidade: licenças gratuitas e bloqueio comercial

Entrega local de 19/10/2026. Base preservada: branch `main`, HEAD `e92c639`,
incluindo as alterações comerciais locais anteriores, sem commit.

## Comportamento entregue

- O Programa de Avaliação existente reúne avaliações de 15/30 dias e cortesias
  de 6/12 meses ou prazo indeterminado. Cortesias não consomem as cinco vagas.
- Busca pelo e-mail cadastrado, conta ativa e e-mail confirmado, concessão
  individual, justificativa obrigatória, renovação, alteração e revogação.
  Gestor/proprietário autorizam; consulta para os demais papéis do painel.
- Auditoria e operação na mesma transação, usando a trava existente. Renovar
  acrescenta prazo ao término atual; alterar recalcula desde o início ou torna
  indeterminado. Prazo já terminado é recusado. Licença encerrada exige nova
  concessão, mantendo o histórico.
- Acesso no tenant abrange os perfis próprio/alugado. Encerramento preserva
  dados, consulta e exportação. Contratação posterior depende de decisão
  explícita do titular e da disponibilidade comercial, sem conversão automática.
- Cortesia é recusada com assinatura em aberto; contratação paga é recusada
  durante a licença. Nenhum cliente, pagamento ou assinatura Asaas é criado
  pela concessão.
- Tela Assinatura mostra origem Nissitech, validade, ausência de cobrança e
  encerramento. O checkout não aparece enquanto a cortesia está ativa.

## Compatibilidade e migrations

`2026_10_22_000100_add_canceled_payment_status.php` permanece com o trabalho
comercial anterior. `2026_10_23_000100_add_courtesy_licenses_to_evaluation.php`
foi concluída sobre a estrutura existente, sem nova tabela/módulo.

As funções antigas `admin.evaluation_find_account` e `admin.evaluation_grants`
mantêm assinaturas e colunas. As consultas ampliadas usam `license_*`. RLS e
permissões mínimas de runtime são preservados. O rollback restaura o programa
anterior e recusa qualquer cortesia já registrada para não perder dados.

Também foi corrigida a seleção de concessões sucessivas com `created_at`
idêntico: a concessão substituta não é encoberta pela anterior revogada, tanto
no model quanto no lookup administrativo. Feedback anterior permanece intacto.

Aplicação e rollback foram verificados somente em `n1rota_test`, por teste que
preserva uma avaliação anterior e desfaz suas alterações em `finally`. O banco
de desenvolvimento e a produção não foram migrados nesta entrega.

## Proteção de cobranças reais

`N1ROTA_BILLING_CHARGES_ENABLED=false` é o padrão, separado de `ENFORCE`.
Sem autorização, `GatewayRegistry::current()` não oferece contratação real;
POST/PUT de produção são bloqueados em `AsaasClient`, antes do HTTP, inclusive
quando chamado diretamente. Sandbox, GET, DELETE e recepção de webhooks são
preservados. O bloqueio também abrange estorno e cancelamento agendado, pois usam
POST/PUT; operações reais exigem uma decisão comercial específica.

Nenhum `.env` real, credencial, conta real, documento jurídico publicado,
VPS ou configuração de produção foi alterado. O arquivo `.env.example` apenas
documenta o padrão seguro.

## Arquivos desta entrega

Arquivos existentes modificados (incluem arquivos que já tinham alterações locais):

- `backend/.env.example`
- `backend/config/n1rota.php`
- `backend/app/Providers/AppServiceProvider.php`
- `backend/app/Console/Commands/CheckEnvironment.php`
- `backend/app/Domain/Billing/Gateway/Asaas/AsaasClient.php`
- `backend/app/Domain/Billing/Gateway/GatewayRegistry.php`
- `backend/app/Domain/Evaluation/Models/EvaluationGrant.php`
- `backend/app/Http/Controllers/Api/V1/Admin/AdminEvaluationController.php`
- `backend/app/Http/Controllers/Api/V1/BillingController.php`
- `backend/routes/api.php`
- `backend/database/migrations/2026_10_23_000100_add_courtesy_licenses_to_evaluation.php`
  (já existia sem commit)
- `frontend/src/features/admin/AdminEvaluationPage.tsx`
- `frontend/src/features/admin/evaluationApi.ts`
- `frontend/src/features/admin/admin.test.tsx` (fixture do contrato ampliado)
- `frontend/src/features/billing/SubscriptionPage.tsx`
- `frontend/src/features/billing/SubscriptionPage.test.tsx`
- `frontend/src/lib/api/contracts.ts`
- `docs/adr/0011-programa-de-avaliacao-e-sessao.md`

Arquivos criados:

- `backend/tests/Feature/Evaluation/CourtesyLicenseTest.php`
- `backend/tests/Feature/Evaluation/CourtesyMigrationTest.php`
- `backend/tests/Feature/Billing/RealChargesGuardTest.php`
- `backend/tests/Feature/Billing/RealChargesApiTest.php`
- `frontend/src/features/admin/adminEvaluation.test.tsx`
- `frontend/playwright.courtesy.config.ts`
- `frontend/e2e-ui/courtesy.spec.ts`
- `docs/evidence/courtesy-licenses.md`

As demais alterações do checkout deixadas anteriormente foram preservadas;
não houve limpeza, reset, commit, push ou deploy.

## Verificação

73 testes backend distintos aprovados, executados em lotes direcionados:

| Arquivo | Testes |
| --- | ---: |
| EvaluationProgramTest | 15 |
| CourtesyLicenseTest | 11 |
| CourtesyMigrationTest | 1 |
| RealChargesGuardTest | 6 |
| RealChargesApiTest | 1 |
| AsaasSandboxTest (API simulada com Http::fake) | 28 |
| GracePeriodTest (inclui conjuntos de dados) | 11 |

Comandos: `php vendor/phpunit/phpunit/phpunit <arquivos acima> --testdox`, em
`backend`, usando `PHP_INI_SCAN_DIR` do projeto. Não houve suíte completa nem
nova homologação externa do sandbox. A falha inicial do teste HTTP de produção
foi corrigida fornecendo um token CSRF válido, sem desativar o middleware.
O teste de empate de datas reproduziu a falha antes da correção e passou depois;
o lote final de avaliação/cortesia/migration passou 27/27.

Frontend: 24 testes direcionados aprovados em `admin.test.tsx`,
`adminEvaluation.test.tsx` e `SubscriptionPage.test.tsx`. O arquivo administrativo
foi verificado novamente após o caso de troca de tipo com assinatura pendente
(8/8). Vitest executado com um worker e timeout de 20 segundos devido à lentidão
local; não houve alteração de expectativas para ocultar falhas.

Playwright: 2/2 casos aprovados, em 390×844 e 1366×860, com APIs mockadas e Vite
isolado, sem Laravel/banco/global setup. Painel e Assinatura sem transbordamento
da página; capturas inspecionadas. Evidências locais em
`frontend/test-results/courtesy-licença-gratuita--fe2fa-inatura-sem-transbordamento-{mobile,desktop}/`
(`painel-licenca.png` e `assinatura-licenca.png`).

Pint: aprovado nos arquivos PHP desta entrega. TypeScript: `npm.cmd run typecheck`
aprovado. Prettier: check aprovado nos nove arquivos frontend envolvidos.
`npm.cmd run lint`: exit 0, sem erros; três avisos preexistentes
`react-refresh/only-export-components` em `rememberedLogin.tsx` (21/50) e
`EvaluationContext.tsx` (21), arquivos não modificados nesta entrega.

## Prontidão e limites

Implementação local pronta para revisão e preparação de deploy, mantendo a
cobrança real desativada por padrão. A publicação precisa coordenar migration
e código: o backend novo consulta `kind`, portanto a migration de cortesia deve
preceder o atendimento pelo código novo. Não é compatível executar o código novo
contra o esquema anterior.

Com `ENFORCE=false`, preserva-se a fase gratuita geral: encerrar uma licença
não restringe o acesso de todas as contas. Com a exigência habilitada, a licença
vigente dá acesso completo e, após o fim, permanecem consulta e exportação.

A ativação comercial segue pendente: documentos jurídicos/aprovação, configuração
deliberada e autorizações de produção; renovação real no mês seguinte e demais
limitações externas registradas na homologação anterior não foram reexecutadas.
Nenhum bloqueador funcional conhecido permanece no escopo das licenças.
