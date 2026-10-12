<?php

/*
 * Parâmetros do N1Rota que variam por ambiente.
 * Política de autenticação provisória (pendência AUTH do doc. mestre §18,
 * registrada em docs/adr/0003-autenticacao-sessao-spa.md).
 */
return [
    'auth' => [
        'login_attempts_per_minute' => (int) env('N1ROTA_LOGIN_ATTEMPTS_PER_MINUTE', 5),
        'registrations_per_hour' => (int) env('N1ROTA_REGISTRATIONS_PER_HOUR', 10),
        'password_min_length' => (int) env('N1ROTA_PASSWORD_MIN_LENGTH', 8),
    ],

    /*
     * Identidades do PostgreSQL (ADR-0007). Comandos que alteram o schema usam a
     * conexão de migrations; a aplicação usa somente a de runtime.
     */
    'database' => [
        'runtime_connection' => 'pgsql',
        'migrations_connection' => 'pgsql_migrations',
        // Comandos executados com a identidade dona do schema.
        'schema_commands' => ['migrate', 'migrate:fresh', 'migrate:install', 'migrate:refresh', 'migrate:reset', 'migrate:rollback', 'migrate:status', 'db:seed', 'db:wipe', 'schema:dump'],
        // Schemas em que toda tabela com tenant_id precisa de RLS forçado.
        'rls_schemas' => ['finance', 'vehicle', 'billing'],
    ],
];
