<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * O cache em banco só apaga uma entrada vencida quando ela é lida de novo:
 * chaves de limitadores de visitantes que não voltam ficariam para sempre.
 * Esta rotina remove as vencidas (minimização: inclui as chaves por cliente).
 */
final class PruneExpiredCache extends Command
{
    protected $signature = 'n1rota:cache:prune-expired';

    protected $description = 'Remove do cache em banco as entradas vencidas (limitadores e afins)';

    public function handle(): int
    {
        if (config('cache.default') !== 'database') {
            $this->line('Cache fora do banco: nada a fazer.');

            return self::SUCCESS;
        }

        $store = config('cache.stores.database');
        $deleted = DB::connection($store['connection'] ?? null)
            ->table($store['table'] ?? 'cache')
            ->where('expiration', '<=', time())
            ->delete();

        $this->info("Entradas vencidas removidas: {$deleted}.");

        return self::SUCCESS;
    }
}
