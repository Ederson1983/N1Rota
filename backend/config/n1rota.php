<?php

use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\SimulatedGateway;

/*
 * Parâmetros do N1Rota que variam por ambiente.
 * Política de autenticação provisória (pendência AUTH do doc. mestre §18,
 * registrada em docs/adr/0003-autenticacao-sessao-spa.md).
 */
return [
    // Canal de atendimento exibido aos clientes. É endereço de contato, não o
    // remetente dos e-mails do sistema (MAIL_FROM_ADDRESS / SMTP).
    'support_email' => env('N1ROTA_SUPPORT_EMAIL', 'nissilab.tech@gmail.com'),

    // Desenvolvimento: endereço da caixa de testes (Mailpit) que retém TODOS os e-mails.
    // As telas avisam onde ver a mensagem. Ignorado fora de local/testing.
    'dev_mailbox_url' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true) ? env('N1ROTA_DEV_MAILBOX_URL') : null,

    'auth' => [
        'login_attempts_per_minute' => (int) env('N1ROTA_LOGIN_ATTEMPTS_PER_MINUTE', 5),
        'registrations_per_hour' => (int) env('N1ROTA_REGISTRATIONS_PER_HOUR', 10),
        'password_min_length' => (int) env('N1ROTA_PASSWORD_MIN_LENGTH', 8),
        // Recusa e-mails cujo domínio não recebe mensagens (sem MX/A). Desligado nos testes (sem DNS real).
        'check_email_domain' => (bool) env('N1ROTA_CHECK_EMAIL_DOMAIN', true),
        // Consulta que falha depois disto (ms) = DNS lento/fora: o cadastro é aceito.
        'email_dns_slow_ms' => (int) env('N1ROTA_EMAIL_DNS_SLOW_MS', 1000),
        // Inatividade que encerra a autenticação (decisão do proprietário: 30 minutos, sempre).
        'idle_minutes' => (int) env('N1ROTA_IDLE_MINUTES', 30),
        // Dados financeiros só depois de confirmar a posse do e-mail.
        'require_verified_email' => (bool) env('N1ROTA_REQUIRE_VERIFIED_EMAIL', true),
        'verification_link_minutes' => (int) env('N1ROTA_VERIFICATION_LINK_MINUTES', 60),
        'verification_resends_per_10_minutes' => (int) env('N1ROTA_VERIFICATION_RESENDS', 3),
        'password_reset_requests_per_15_minutes' => (int) env('N1ROTA_PASSWORD_RESET_REQUESTS', 5),
        'password_reset_attempts_per_15_minutes' => (int) env('N1ROTA_PASSWORD_RESET_ATTEMPTS', 10),
    ],

    /*
     * Billing (ADR-0008). "simulated" só é aceito em local/testing e nunca
     * movimenta dinheiro. Com enforce=false
     * (padrão, até o lançamento comercial) todo tenant tem acesso completo.
     */
    /*
     * Nissitech Central (v6.3): eventos de assinatura, cobrança, pagamento e suporte por outbox, e
     * retorno do atendimento. Sem URL/credencial a outbox acumula e nada falha no produto.
     */
    'central' => [
        'url' => rtrim((string) env('N1ROTA_CENTRAL_URL', ''), '/'),
        // Endereço da Central visto pelo navegador (autorização do acesso da equipe), quando difere do
        // endereço usado servidor a servidor (rede interna). Vazio = o mesmo de url.
        'public_url' => rtrim((string) env('N1ROTA_CENTRAL_PUBLIC_URL', ''), '/'),
        'product_id' => 'n1rota',
        'environment' => (string) env('N1ROTA_CENTRAL_ENVIRONMENT', env('APP_ENV') === 'production' ? 'production' : 'sandbox'),
        'key_id' => (string) env('N1ROTA_CENTRAL_KEY_ID', ''),
        'secret' => (string) env('N1ROTA_CENTRAL_SECRET', ''),
        // Endereço do painel da Central para o "Atender na Central" do administrativo.
        'admin_url' => rtrim((string) env('N1ROTA_CENTRAL_ADMIN_URL', ''), '/'),
        // Acesso da equipe (OAuth2 Authorization Code + PKCE S256, scope staff). O emissor é conferido no staff/me.
        'issuer' => rtrim((string) env('N1ROTA_CENTRAL_ISSUER', env('N1ROTA_CENTRAL_URL', '')), '/'),
        'oauth_client_id' => (string) env('N1ROTA_CENTRAL_OAUTH_CLIENT_ID', ''),
        'oauth_client_secret' => (string) env('N1ROTA_CENTRAL_OAUTH_CLIENT_SECRET', ''),
        'oauth_redirect_uri' => (string) env('N1ROTA_CENTRAL_OAUTH_REDIRECT_URI', rtrim((string) env('APP_URL', ''), '/').'/api/v1/admin/sso/callback'),
        'revalidate_seconds' => 60,
        // Envio agendado (a cada minuto) só depois da ativação explícita; o despacho manual funciona sempre.
        'scheduled_dispatch' => filter_var(env('N1ROTA_CENTRAL_SCHEDULED_DISPATCH', false), FILTER_VALIDATE_BOOL),
        'batch' => 20,
        'timeout_seconds' => 10,
        'window_seconds' => 300,
    ],

    'billing' => [
        // Planos de teste (e publicação sem provedor real) só em desenvolvimento e testes.
        'development_catalog' => in_array(env('APP_ENV', 'production'), ['local', 'testing'], true),
        'enforce' => (bool) env('N1ROTA_BILLING_ENFORCE', false),
        // Autorização explícita para CRIAR/ALTERAR cobranças reais. Independente
        // de enforce (controle de acesso); sandbox continua disponível sem ela.
        'charges_enabled' => filter_var(env('N1ROTA_BILLING_CHARGES_ENABLED', false), FILTER_VALIDATE_BOOL),
        'gateway' => env('N1ROTA_BILLING_GATEWAY'),
        'simulated_webhook_secret' => (string) env('N1ROTA_BILLING_SIMULATED_WEBHOOK_SECRET', ''),
        // Provedores conhecidos. Um gateway real (Asaas, Mercado Pago, Efí) entra aqui
        // como nova classe PaymentGateway, com credenciais próprias no ambiente.
        'providers' => [
            'simulated' => [
                'class' => SimulatedGateway::class,
                'environments' => ['local', 'testing'],
            ],
            // Asaas: sandbox em desenvolvimento e testes; conta real só em produção.
            // Só fica ativo com N1ROTA_BILLING_GATEWAY=asaas no ambiente.
            'asaas' => [
                'class' => AsaasGateway::class,
                'environments' => ['local', 'testing', 'production'],
            ],
        ],
        // Asaas: cada ambiente lê SÓ as suas credenciais. Produção usa a conta real
        // (N1ROTA_ASAAS_API_KEY, endereço fixo api.asaas.com); desenvolvimento e
        // testes usam o sandbox (N1ROTA_ASAAS_SANDBOX_*). O cliente ainda confere o
        // par endereço × tipo da chave. Vazias = integração indisponível.
        'asaas' => env('APP_ENV') === 'production' ? [
            'production' => true,
            'api_key' => (string) env('N1ROTA_ASAAS_API_KEY', ''),
            'base_url' => 'https://api.asaas.com',
            'webhook_token' => (string) env('N1ROTA_ASAAS_WEBHOOK_TOKEN', ''),
        ] : [
            'production' => false,
            'api_key' => (string) env('N1ROTA_ASAAS_SANDBOX_API_KEY', ''),
            'base_url' => (string) env('N1ROTA_ASAAS_SANDBOX_BASE_URL', 'https://api-sandbox.asaas.com'),
            'webhook_token' => (string) env('N1ROTA_ASAAS_SANDBOX_WEBHOOK_TOKEN', ''),
        ],
    ],

    /*
     * Privacidade (LGPD). Prazos de retenção ainda não definidos juridicamente:
     * sem N1ROTA_DELETION_ERASE_AFTER_DAYS, exclusões confirmadas ficam
     * registradas e aguardando, e nenhum dado é apagado automaticamente.
     */
    'privacy' => [
        'deletion_link_minutes' => (int) env('N1ROTA_DELETION_LINK_MINUTES', 60),
        'erase_after_days' => env('N1ROTA_DELETION_ERASE_AFTER_DAYS') === null || env('N1ROTA_DELETION_ERASE_AFTER_DAYS') === ''
            ? null
            : (int) env('N1ROTA_DELETION_ERASE_AFTER_DAYS'),
        // Apagamento irreversível automático (agendador) só com autorização explícita,
        // mesmo com o prazo definido; sem ela, apenas manualmente com --confirmar.
        'auto_erase' => filter_var(env('N1ROTA_PRIVACY_AUTO_ERASE', false), FILTER_VALIDATE_BOOL),
        // Registros de cobrança podem ter retenção fiscal: preservados até decisão jurídica.
        'retain_billing_records' => true,
        'exports_per_hour' => (int) env('N1ROTA_EXPORTS_PER_HOUR', 5),
    ],

    /*
     * Programa de Avaliação: acesso experimental concedido pela equipe (15 ou
     * 30 dias, sem cobrança, sem renovação). O limite de vagas simultâneas é
     * aplicado no banco (admin.grant_evaluation) com este valor.
     */
    'evaluation' => [
        'max_active' => (int) env('N1ROTA_EVALUATION_MAX_ACTIVE', 5),
        // Após o fim do período, prazo para enviar a avaliação final (sem reativar o acesso).
        'feedback_grace_days' => (int) env('N1ROTA_EVALUATION_FEEDBACK_GRACE_DAYS', 7),
        'feedback_per_hour' => (int) env('N1ROTA_EVALUATION_FEEDBACK_PER_HOUR', 10),
    ],

    /*
     * Funil comercial (ADR-0010): intenção de contratação → checkout no
     * provedor → conta criada só após pagamento confirmado por webhook.
     */
    'sales' => [
        // Prazo da intenção sem pagamento (depois disso, é preciso recomeçar).
        'intent_ttl_hours' => (int) env('N1ROTA_SALES_INTENT_TTL_HOURS', 72),
        // Validade de uma sessão de checkout aberta no provedor simulado.
        'simulated_checkout_minutes' => (int) env('N1ROTA_SALES_SIMULATED_CHECKOUT_MINUTES', 60),
        'activation_link_hours' => (int) env('N1ROTA_SALES_ACTIVATION_LINK_HOURS', 48),
        'intents_per_hour_per_ip' => (int) env('N1ROTA_SALES_INTENTS_PER_HOUR', 10),
        'checkouts_per_minute_per_ip' => (int) env('N1ROTA_SALES_CHECKOUTS_PER_MINUTE', 10),
        // Retenção de UTMs e identificadores de clique das intenções (dias).
        'attribution_retention_days' => (int) env('N1ROTA_SALES_ATTRIBUTION_RETENTION_DAYS', 180),
        // Plano oferecido quando a página de vendas não indica outro.
        'default_plan' => env('N1ROTA_SALES_DEFAULT_PLAN'),
    ],

    /*
     * Mensuração de anúncios. Tudo desligado por padrão: os adaptadores só
     * atuam com credenciais no ambiente E consentimento de publicidade do
     * visitante. Tokens de servidor nunca são expostos ao navegador.
     */
    'marketing' => [
        'site_url' => rtrim((string) env('N1ROTA_SITE_URL', 'http://localhost:4321'), '/'),
        'meta' => [
            'pixel_id' => (string) env('N1ROTA_META_PIXEL_ID', ''),
            'capi_enabled' => (bool) env('N1ROTA_META_CAPI_ENABLED', false),
            'capi_token' => (string) env('N1ROTA_META_CAPI_TOKEN', ''),
            'test_event_code' => (string) env('N1ROTA_META_TEST_EVENT_CODE', ''),
            'graph_version' => (string) env('N1ROTA_META_GRAPH_VERSION', 'v21.0'),
        ],
        'google' => [
            // Google tag (navegador): ID "AW-..." e rótulos das conversões.
            'ads_id' => (string) env('N1ROTA_GOOGLE_ADS_ID', ''),
            'lead_label' => (string) env('N1ROTA_GOOGLE_ADS_LEAD_LABEL', ''),
            'checkout_label' => (string) env('N1ROTA_GOOGLE_ADS_CHECKOUT_LABEL', ''),
            // Upload de compras confirmadas pelo servidor (Google Ads API).
            'server_upload_enabled' => (bool) env('N1ROTA_GOOGLE_ADS_SERVER_UPLOAD', false),
            'developer_token' => (string) env('N1ROTA_GOOGLE_ADS_DEVELOPER_TOKEN', ''),
            'customer_id' => (string) env('N1ROTA_GOOGLE_ADS_CUSTOMER_ID', ''),
            'purchase_conversion_action' => (string) env('N1ROTA_GOOGLE_ADS_PURCHASE_ACTION', ''),
            'access_token' => (string) env('N1ROTA_GOOGLE_ADS_ACCESS_TOKEN', ''),
            'api_version' => (string) env('N1ROTA_GOOGLE_ADS_API_VERSION', 'v18'),
        ],
    ],

    // Endereço do SPA usado nos links enviados por e-mail.
    'frontend_url' => rtrim((string) env('FRONTEND_URL', 'http://localhost:5173'), '/'),

    /*
     * Identidades do PostgreSQL (ADR-0007). Comandos que alteram o schema usam a
     * conexão de migrations; a aplicação usa somente a de runtime.
     */
    'database' => [
        'runtime_connection' => 'pgsql',
        'migrations_connection' => 'pgsql_migrations',
        // Comandos executados com a identidade dona do schema.
        'schema_commands' => ['migrate', 'migrate:fresh', 'migrate:install', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'migrate:status', 'db:seed', 'db:wipe', 'schema:dump', 'n1rota:billing:plan'],
        // Schemas em que toda tabela com tenant_id precisa de RLS forçado.
        'rls_schemas' => ['finance', 'vehicle', 'billing', 'evaluation', 'support'],
        // Banco acessível só pela rede interna da stack (deploy/n1rota/compose.yml).
        'private_network' => (bool) env('N1ROTA_DB_PRIVATE_NETWORK', false),
    ],
];
