<?php

namespace App\Console\Commands;

use App\Domain\Privacy\Actions\ProcessAccountDeletion;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Privacy\RetentionPolicy;
use Illuminate\Console\Command;

/**
 * Processa exclusões confirmadas cujo prazo venceu. Sem prazo de retenção
 * configurado (N1ROTA_DELETION_ERASE_AFTER_DAYS), apenas informa as
 * solicitações pendentes: nada é apagado automaticamente.
 *
 * Com prazo definido, o apagamento (irreversível) só acontece com
 * N1ROTA_PRIVACY_AUTO_ERASE=true ou execução manual com --confirmar;
 * --simular lista o que venceu sem apagar nada.
 */
final class ProcessAccountDeletions extends Command
{
    protected $signature = 'n1rota:privacy:process-deletions
        {--simular : Lista as exclusões vencidas sem apagar nada}
        {--confirmar : Autoriza o apagamento nesta execução manual}';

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

        $authorized = RetentionPolicy::autoEraseAllowed() || $this->option('confirmar') === true;
        if ($this->option('simular') === true || ! $authorized) {
            foreach ($due as $request) {
                $this->line("Seria excluída: solicitação {$request->id} (prevista para {$request->scheduled_for}).");
            }
            $this->warn($authorized
                ? "Simulação: {$due->count()} exclusão(ões) vencida(s). Nada foi apagado."
                : "Apagamento automático não autorizado (N1ROTA_PRIVACY_AUTO_ERASE): {$due->count()} exclusão(ões) vencida(s) aguardando. Nada foi apagado. Para executar manualmente: --confirmar.");

            return self::SUCCESS;
        }

        foreach ($due as $request) {
            $process->handle($request);
            $this->line("Exclusão concluída: solicitação {$request->id}.");
        }

        $this->info("{$due->count()} exclusão(ões) processada(s).");

        return self::SUCCESS;
    }
}
