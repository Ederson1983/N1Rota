<?php

namespace App\Console\Commands;

use App\Domain\Central\CentralDispatcher;
use Illuminate\Console\Command;

/** Envia a outbox de eventos à Nissitech Central (agendado a cada minuto; seguro para repetir). */
final class DispatchCentralEvents extends Command
{
    protected $signature = 'n1rota:central:dispatch {--limit= : Máximo de eventos neste ciclo}';

    protected $description = 'Envia os eventos pendentes da outbox à Nissitech Central.';

    public function handle(CentralDispatcher $dispatcher): int
    {
        $stats = $dispatcher->dispatch($this->option('limit') === null ? null : (int) $this->option('limit'));
        if ($stats['skipped'] !== null) {
            $this->warn($stats['skipped']);

            return self::SUCCESS;
        }
        $this->line(sprintf('Central: %d reivindicado(s), %d entregue(s), %d para nova tentativa, %d com falha.', $stats['claimed'], $stats['delivered'], $stats['retry'], $stats['failed']));

        return self::SUCCESS;
    }
}
