<?php

namespace App\Console\Commands;

use App\Domain\Central\CentralDispatcher;
use Illuminate\Console\Command;

/**
 * Estado da integração com a Nissitech Central (somente leitura, sem segredos): configuração,
 * pendentes e idade do mais antigo, retentativas, falhas, último envio entregue e pendentes por
 * tipo. Sai com código 1 se houver falha ou pendente mais antigo que --max-age (alerta externo).
 */
final class CentralIntegrationStatus extends Command
{
    protected $signature = 'n1rota:central:status {--json : Saída em JSON} {--max-age=900 : Segundos aceitáveis para o pendente mais antigo}';

    protected $description = 'Mostra o estado da outbox de eventos para a Nissitech Central.';

    public function handle(CentralDispatcher $dispatcher): int
    {
        $s = $dispatcher->status();
        $unhealthy = $s['failed'] > 0 || ($s['oldest_pending_age_seconds'] ?? 0) > (int) $this->option('max-age');
        if ($this->option('json')) {
            $this->line((string) json_encode($s + ['healthy' => ! $unhealthy], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line(sprintf('Configurada: %s (%s)', $s['configured'] ? 'sim' : 'não', $s['environment'] ?: '—'));
            $this->line(sprintf('Pendentes: %d (mais antigo há %s s) · em envio: %d · em nova tentativa: %d · falhas: %d · entregues: %d',
                $s['pending'], $s['oldest_pending_age_seconds'] ?? '—', $s['sending'], $s['retrying'], $s['failed'], $s['delivered']));
            $this->line('Último entregue: '.($s['last_delivered'] === null ? 'nenhum' : "{$s['last_delivered']['event_type']} em {$s['last_delivered']['at']} (HTTP {$s['last_delivered']['http_status']})"));
            foreach ($s['failures'] as $f) {
                $this->line("Falha: {$f['event_type']} {$f['event_id']} (HTTP {$f['last_http_status']}): {$f['last_error']}");
            }
        }

        return $unhealthy ? self::FAILURE : self::SUCCESS;
    }
}
