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
];
