<?php

namespace App\Console\Commands;

use App\Domain\Support\CentralAttachments;
use Illuminate\Console\Command;

/** Busca os anexos pendentes das respostas da equipe na Nissitech Central (agendado; seguro para repetir). */
final class FetchCentralAttachments extends Command
{
    protected $signature = 'n1rota:support:fetch-attachments
        {--limit=20 : Máximo de anexos neste ciclo}
        {--retry-failed : Devolve à fila os anexos que falharam antes de buscar}';

    protected $description = 'Busca, valida e guarda em disco privado os anexos das respostas da Central.';

    public function handle(CentralAttachments $attachments): int
    {
        if ($this->option('retry-failed')) {
            $this->line(sprintf('Anexos devolvidos à fila: %d.', $attachments->retryFailed()));
        }
        $stats = $attachments->fetchDue((int) $this->option('limit'));
        $this->line(sprintf('Anexos: %d reivindicado(s), %d disponível(is), %d para nova tentativa, %d com falha.', $stats['claimed'], $stats['available'], $stats['retry'], $stats['failed']));

        return self::SUCCESS;
    }
}
