<?php

use Illuminate\Support\Facades\Schedule;

// Agendamentos executados pelo serviço scheduler (php artisan schedule:work).

// Exclusões confirmadas: só apaga com retenção configurada (ver config/n1rota.php).
Schedule::command('n1rota:privacy:process-deletions')->dailyAt('04:00')->withoutOverlapping();

// Tokens de redefinição de senha expirados.
Schedule::command('auth:clear-resets')->daily();

// Funil comercial: checkouts e intenções vencidos, retenção da atribuição de campanha.
Schedule::command('n1rota:sales:maintain')->hourly()->withoutOverlapping();

// Billing: efetiva cancelamentos agendados de assinaturas simuladas (o provedor real envia o próprio evento).
Schedule::command('n1rota:billing:maintain')->hourly()->withoutOverlapping();

// Conciliação diária do billing real: divergências ficam no log do scheduler (a rotina não corrige nada).
Schedule::command('n1rota:billing:reconcile')->dailyAt('05:00')->withoutOverlapping();

// Cache em banco: remove entradas vencidas (chaves dos limitadores por cliente não ficam guardadas).
Schedule::command('n1rota:cache:prune-expired')->hourly()->withoutOverlapping();

// Nissitech Central: envia a outbox de eventos (assinatura, cobrança, pagamento, suporte). Sem
// configuração os eventos ficam pendentes; nada no produto depende da Central.
Schedule::command('n1rota:central:dispatch')->everyMinute()->withoutOverlapping();

// Cortesias: aviso confirmado antes de contar 7 dias; worker envia os e-mails.
Schedule::command('n1rota:evaluation:maintain')->everyMinute()->withoutOverlapping();
