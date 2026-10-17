<?php

namespace App\Notifications\Concerns;

use Illuminate\Bus\Queueable;

/**
 * E-mails transacionais entregues pela fila (worker): a requisição não
 * depende do SMTP, falhas temporárias são repetidas com espera crescente e
 * o que esgotar as tentativas fica em failed_jobs (nunca some em silêncio).
 * Junto com ShouldBeEncrypted, tokens de links não ficam legíveis na tabela jobs.
 */
trait DeliveredByQueue
{
    use Queueable;

    public int $tries = 5;

    /** @return list<int> segundos entre as tentativas */
    public function backoff(): array
    {
        return [60, 300, 900, 1800];
    }
}
