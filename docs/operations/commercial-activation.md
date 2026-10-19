# Jornada comercial: ativação, retomada e atendimento

Implementação local. Este documento não autoriza publicação, vendas ou operações no Asaas.

## Ativação e recuperação

- Cadastro comercial cria usuário `pending_activation`, tenant e intenção de contratação; não autentica nem emite token de acesso ao aplicativo.
- `/contratar/{publicId}` é uma capacidade secreta, aleatória, de acompanhamento e retomada. Não concede sessão no aplicativo; apresenta somente e-mail mascarado. Não compartilhar nem registrar seu identificador em atendimento público, analytics ou logs. O mapa de logs Nginx mascara esse caminho e o caminho da API correspondente.
- O checkout público usa `StartSubscription` e o mesmo adaptador Asaas da área Assinatura. Persiste a referência local antes do HTTP. Timeout não apaga essa referência; a retomada procura a assinatura remota correspondente antes de criar outra. Webhook de referência ainda não vinculada pode confirmar o vínculo mediante GET autenticado ao próprio Asaas.
- Cadastro repetido não altera senha, endereço ou vínculo financeiro de conta existente. A recuperação responde genericamente, possui limites por IP e e-mail e entrega o link somente ao endereço cadastrado. E-mail digitado não é prova de identidade.
- Pagamento criado, Pix pendente, cartão recusado e retorno do navegador não ativam conta. Após confirmação, o link por e-mail tem hash no banco, expiração e uso único. Seu consumo revalida pagamento não estornado, confirma o endereço e ativa a conta.
- Falha no envio ou expiração do link: recuperar a contratação ou reenviar a ativação; não pedir novo pagamento. A fila existente mantém as tentativas de entrega. Conferir falhas da fila pelo procedimento operacional vigente.
- Endereço informado incorretamente: atendimento deve conferir titularidade e evidências de contratação e pagamento por canal privado. Não transferir conta ou pagamento apenas por outro e-mail informado. Não há alteração automática de endereço no fluxo anônimo; sem comprovação, manter bloqueio e encaminhar cancelamento/restituição aplicável.
- Clientes anteriores, administradores, avaliações e cortesias não recebem o estado novo retroativamente. Após ativação, atrasos seguem tolerância e suspensão parcial existentes, sem novo bloqueio de login por primeiro pagamento.

## Atendimento: cancelamento, arrependimento e restituição

Responsável perante o consumidor: Nissitech. Canal acessível sem login: **nissilab.tech@gmail.com**, além do WhatsApp oficial já publicado na aplicação. O consumidor não deve ser encaminhado a resolver diretamente com o Asaas.

1. Confirmar imediatamente o recebimento pelo mesmo canal, conservar protocolo/conversa e data/hora. Registrar identificação do responsável, contratação, referências internas, motivo, providências e resultado no histórico de atendimento existente. Usar a nota da assinatura e ações administrativas auditadas quando houver assinatura vinculada; não substituir o comprovante de atendimento por um status financeiro.
2. Distinguir cancelamento de renovação (preserva período pago), arrependimento legal (desfazimento com restituição devida) e estorno (processamento financeiro). Conferir o marco jurídico aplicável ao prazo do art. 49 do CDC; o botão atual calculado a partir do pagamento não limita solicitações legítimas recebidas por outros canais. Observar também o Decreto 7.962/2013. Não negar automaticamente pedido pelo simples desaparecimento do botão.
3. Conferir titularidade por canal privado e localizar assinatura/cobrança. Nunca solicitar dados completos de cartão ou registrar CPF, credenciais e links secretos em notas ou logs. A equipe autorizada consulta as evidências necessárias no painel Asaas.
4. Cancelamento comum: usar ação existente para encerrar renovação, conferir estado no Asaas e preservar o período pago. Arrependimento/contratação desfeita: interromper recorrência no Asaas e conferir cobranças futuras e pendentes antes da restituição. Conferir o resultado também na conciliação existente. Não criar assinatura substituta ou cobrança para compensar erro operacional.
5. Restituição devida: operador autorizado solicita o estorno da cobrança correta no painel Asaas, tanto para Pix como cartão. Conferir o valor, a situação e o identificador da operação antes de repetir uma solicitação. Se a opção não estiver disponível, abrir atendimento com Asaas e acompanhar; a Nissitech continua responsável por atender o consumidor e providenciar a restituição devida. Não prometer crédito instantâneo nem reembolso automático fora da lei/contrato.
6. Solicitação enviada não significa estorno concluído. Registrar pendência/falha/recusa e comunicar ao consumidor; conferir conclusão no provedor e evento `PAYMENT_REFUNDED`. Manter evidência e acompanhamento até solução; não marcar pagamento como estornado manualmente para ocultar falha.
7. No primeiro pagamento de contratação comercial, `PAYMENT_REFUNDED` invalida tokens de ativação, encerra recorrência remota e assinatura paga local e coloca a contratação em análise. Antes da ativação, não libera conta. Depois da ativação, conserva login e dados; acesso financeiro segue assinatura cancelada e as flags de acesso vigentes. Estornos de outras mensalidades preservam o tratamento financeiro anterior e exigem conferência administrativa do período e do cancelamento cabível.
8. Falha ao encerrar recorrência durante o webhook: processamento falha, transação local é revertida e a caixa idempotente conserva a falha para reentrega; atendimento deve interromper a recorrência no painel e acompanhar reprocessamento. Não considerar a contratação resolvida enquanto isso estiver pendente.
9. Contestação/chargeback: acompanhar alertas e situação no painel Asaas, registrar evidências e tratar com atendimento do provedor. Conferir/cancelar recorrência pela ação existente quando cabível e verificar acesso e conciliação. Os 11 eventos atuais não oferecem automação específica de chargeback; esse acompanhamento é indispensável. Não presumir que contestação significa estorno concluído.

Os eventos mantidos são `PAYMENT_CREATED`, `PAYMENT_CONFIRMED`, `PAYMENT_RECEIVED`, `PAYMENT_OVERDUE`, `PAYMENT_CREDIT_CARD_CAPTURE_REFUSED`, `PAYMENT_REPROVED_BY_RISK_ANALYSIS`, `PAYMENT_REFUNDED`, `PAYMENT_DELETED`, `PAYMENT_RESTORED`, `SUBSCRIPTION_DELETED` e `SUBSCRIPTION_INACTIVATED`. Não foram acrescentados eventos.

## Condições para futura publicação e ativação

- Aplicar a migration aditiva `2026_10_25_000100_add_commercial_activation.php` pelo procedimento existente com backup. Ela não modifica concessões; seu rollback recusa eliminar cadastros comerciais existentes.
- Publicar código, frontend e regras de mascaramento de logs Nginx e Caddy pelo procedimento existente, somente após autorização específica. O proxy de borda também recebe o link secreto e deve omiti-lo dos logs.
- Aprovar e publicar as três minutas e conferir seus links. O aceite registra as versões publicadas; contratação real continua bloqueada sem elas. Nenhuma minuta foi editada por esta implementação.
- Manter gateway vazio, plano em draft e `N1ROTA_BILLING_CHARGES_ENABLED=false`/`N1ROTA_BILLING_ENFORCE=false` até autorização final. Esta implementação não altera essas configurações. Gateway selecionado não supera a trava de cobranças no cliente HTTP de produção.
- Atendimento deve operar o canal, confirmar recebimentos e executar o procedimento de restituição. Sem atendimento operacional capaz de cumprir essas providências, a comercialização fica impedida.

Referências oficiais: [CDC, art. 49](https://www.planalto.gov.br/ccivil_03/leis/l8078compilado.htm) e [Decreto 7.962/2013](https://www.planalto.gov.br/ccivil_03/_ato2011-2014/2013/decreto/d7962.htm).

## Validação local

- 153 testes direcionados de backend aprovados em grupos: jornada comercial, upgrade aditivo com preservação das três cortesias, motor Asaas com HTTP falso (incluindo os 11 eventos), funil anterior, cancelamento, documentos/aceites, cortesias, cadastro, campanhas, sessões, e-mail, recuperação de senha e telefone no cadastro. A suíte completa não foi executada.
- 24 testes de frontend aprovados (autenticação, tracking e administração); 4 cenários Playwright aprovados em celular e desktop, incluindo cadastro sem sessão, revisão Pix, retomada, recuperação e exigência do link após pagamento. O cadastro foi novamente verificado nas duas telas após os ajustes finais de atribuição/consentimento.
- Build TypeScript/Vite, ESLint, Prettier, Pint e `git diff --check` aprovados. Configurações Nginx e Caddy validadas em contêineres descartáveis locais, com rede desabilitada.
- API Asaas inteiramente simulada nos testes, com bloqueio de requisições não previstas. Nenhuma chamada ao Asaas real ou Sandbox remoto, operação financeira, alteração na VPS ou publicação foi realizada. A migration foi aplicada somente no banco de testes.
- As três minutas jurídicas já modificadas anteriormente foram preservadas. Não houve commit, push ou deploy; as alterações estão exclusivamente no diretório de trabalho.

## Inventário desta implementação local

- backend/app/Domain/Billing/Actions/ApplyProviderEvent.php
- backend/app/Domain/Billing/Actions/StartSubscription.php
- backend/app/Domain/Billing/Gateway/Asaas/AsaasGateway.php
- backend/app/Domain/Billing/ProcessWebhook.php
- backend/app/Domain/Identity/Actions/RegisterDriver.php
- backend/app/Domain/Identity/Actions/ResetUserPassword.php
- backend/app/Domain/Identity/Enums/UserStatus.php
- backend/app/Domain/Identity/Models/User.php
- backend/app/Domain/Sales/Actions/IdentifyBuyer.php
- backend/app/Domain/Sales/Actions/OpenCheckout.php
- backend/app/Domain/Sales/Actions/ProvisionPaidAccount.php
- backend/app/Domain/Sales/CommercialActivation.php
- backend/app/Domain/Sales/Models/CheckoutIntent.php
- backend/app/Domain/Sales/Notifications/ResumeCheckoutNotification.php
- backend/app/Http/Controllers/Api/V1/Admin/AdminAccountController.php
- backend/app/Http/Controllers/Api/V1/Auth/RegisterController.php
- backend/app/Http/Controllers/Api/V1/Sales/ActivationController.php
- backend/app/Http/Controllers/Api/V1/Sales/CheckoutIntentController.php
- backend/app/Http/Requests/Auth/RegisterRequest.php
- backend/database/migrations/2026_10_25_000100_add_commercial_activation.php
- backend/routes/api.php
- backend/tests/Feature/Auth/EmailDomainTest.php
- backend/tests/Feature/Auth/EmailVerificationTest.php
- backend/tests/Feature/Auth/RegistrationTest.php
- backend/tests/Feature/Auth/SessionPolicyTest.php
- backend/tests/Feature/Auth/SignupAttributionTest.php
- backend/tests/Feature/Identity/PhoneAndActivityTest.php
- backend/tests/Feature/Sales/CommercialJourneyTest.php
- backend/tests/Feature/Sales/CommercialMigrationTest.php
- backend/tests/TestCase.php
- deploy/n1rota/nginx/n1rota.conf
- deploy/vps/Caddyfile
- docs/operations/commercial-activation.md
- frontend/e2e-ui/commercial.spec.ts
- frontend/src/features/admin/AdminAccountDetailPage.tsx
- frontend/src/features/admin/adminApi.ts
- frontend/src/features/admin/labels.ts
- frontend/src/features/auth/authApi.ts
- frontend/src/features/auth/RegisterPage.tsx
- frontend/src/features/sales/CommercialCheckoutReview.tsx
- frontend/src/features/sales/ContractPage.tsx
- frontend/src/features/sales/IntentStatusPage.tsx
- frontend/src/features/sales/RecoverCheckoutForm.tsx
- frontend/src/features/sales/salesApi.ts
- frontend/src/features/session/SessionContext.ts
- frontend/src/features/session/SessionProvider.tsx
- frontend/src/lib/tracking/tracker.ts
- frontend/src/lib/tracking/tracking.test.ts
