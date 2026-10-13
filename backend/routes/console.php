<?php

use Illuminate\Support\Facades\Schedule;

// Agendamentos executados pelo serviço scheduler (php artisan schedule:work).

// Exclusões confirmadas: só apaga com retenção configurada (ver config/n1rota.php).
Schedule::command('n1rota:privacy:process-deletions')->dailyAt('04:00')->withoutOverlapping();

// Tokens de redefinição de senha expirados.
Schedule::command('auth:clear-resets')->daily();
