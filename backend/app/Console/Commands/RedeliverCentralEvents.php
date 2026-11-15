<?php

namespace App\Console\Commands;

use App\Domain\Central\CentralDispatcher;
use Illuminate\Console\Command;

/**
 * Reenvio AUTORIZADO à Central de eventos já entregues (ou com falha), para provar a deduplicação ou
 * recuperar uma pendência: o evento volta à fila com o MESMO event_id e corpo; o despacho seguinte
 * renova só timestamp e assinatura. Não cria evento novo nem altera dado de negócio.
 */
final class RedeliverCentralEvents extends Command
{
    protected $signature = 'n1rota:central:redeliver {event_id* : event_id(s) da outbox} {--confirm : Confirma o reenvio autorizado}';

    protected $description = 'Devolve à fila eventos já entregues à Central, preservando event_id e corpo.';

    public function handle(CentralDispatcher $dispatcher): int
    {
        if (! $this->option('confirm')) {
            $this->warn('Reenvio não executado: confirme com --confirm.');

            return self::FAILURE;
        }
        $requeued = $dispatcher->redeliver(array_values((array) $this->argument('event_id')));
        $this->line("Reenvio: {$requeued} evento(s) de volta à fila, com o mesmo event_id e corpo. Envie com n1rota:central:dispatch --event=<event_id>.");

        return $requeued > 0 ? self::SUCCESS : self::FAILURE;
    }
}
