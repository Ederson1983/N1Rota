<?php

namespace App\Console\Commands;

use App\Domain\Billing\Reconciliation;
use Illuminate\Console\Command;

/** Conciliação local do billing (agendável); sai com erro quando há divergência. */
final class ReconcileBilling extends Command
{
    protected $signature = 'n1rota:billing:reconcile {--simulados : Confere o universo do provedor simulado em vez do real}';

    protected $description = 'Confronta assinaturas, cobranças e eventos e lista divergências (não corrige nada)';

    public function handle(Reconciliation $reconciliation): int
    {
        $simulated = (bool) $this->option('simulados');
        $found = $reconciliation->run($simulated);
        $scope = $simulated ? 'simulado' : 'real';

        if ($found === []) {
            $this->info("Conciliação ({$scope}): nenhuma divergência.");

            return self::SUCCESS;
        }

        $this->table(['Divergência', 'Assinatura', 'Detalhe'], array_map(
            fn (array $item): array => [$item['label'], $item['subscription_id'] ?? '—', $item['detail']],
            $found,
        ));
        $this->error(count($found)." divergência(s) no universo {$scope}.");

        return self::FAILURE;
    }
}
