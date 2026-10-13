<?php

namespace App\Console\Commands;

use App\Domain\Privacy\Actions\ProcessAccountDeletion;
use App\Domain\Privacy\Models\PrivacyRequest;
use Illuminate\Console\Command;

/**
 * Processa exclusões confirmadas cujo prazo venceu. Sem prazo de retenção
 * configurado (N1ROTA_DELETION_ERASE_AFTER_DAYS), apenas informa as
 * solicitações pendentes: nada é apagado automaticamente.
 */
final class ProcessAccountDeletions extends Command
{
    protected $signature = 'n1rota:privacy:process-deletions';

    protected $description = 'Processa exclusões de conta confirmadas conforme a retenção configurada';

    public function handle(ProcessAccountDeletion $process): int
    {
        $confirmed = PrivacyRequest::query()
            ->where('type', PrivacyRequest::TYPE_DELETION)
            ->where('status', PrivacyRequest::CONFIRMED);

        if (config('n1rota.privacy.erase_after_days') === null) {
            $this->warn("Retenção não definida: {$confirmed->count()} exclusão(ões) confirmada(s) aguardando. Nada foi apagado.");

            return self::SUCCESS;
        }

        $due = $confirmed->whereNotNull('scheduled_for')->where('scheduled_for', '<=', now())->get();

        foreach ($due as $request) {
            $process->handle($request);
            $this->line("Exclusão concluída: solicitação {$request->id}.");
        }

        $this->info("{$due->count()} exclusão(ões) processada(s).");

        return self::SUCCESS;
    }
}
