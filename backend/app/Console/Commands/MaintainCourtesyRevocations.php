<?php

namespace App\Console\Commands;

use App\Domain\Admin\AdminAudit;
use App\Domain\Evaluation\Jobs\SendCourtesyRevocationNotice;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class MaintainCourtesyRevocations extends Command
{
    protected $signature = 'n1rota:evaluation:maintain';

    protected $description = 'Efetiva revogações de cortesia avisadas e enfileira os avisos pendentes';

    public function handle(AdminAudit $audit): int
    {
        $count = DB::transaction(function () use ($audit): int {
            $rows = DB::select('select * from admin.apply_courtesy_revocations(?)', [now()->toImmutable()]);
            foreach ($rows as $row) {
                $grant = DB::selectOne('select user_id from admin.license_grant(?)', [$row->grant_id]);
                $audit->record(null, 'system.courtesy_revoked', 'user', $grant->user_id, [
                    'grant_id' => $row->grant_id, 'revocation_id' => $row->id, 'effective_at' => $row->effective_at,
                    'requested_by' => $row->requested_by,
                ]);
            }

            return count($rows);
        });

        // Outbox persistente: perda do worker ou da publicação na fila não perde a solicitação.
        foreach (DB::select('select * from admin.courtesy_revocations()') as $row) {
            if (in_array($row->state, ['pending', 'failed', 'executed'], true) && $row->notification_status !== 'sent'
                && $row->notification_attempts < 5
                && ($row->next_attempt_at === null || CarbonImmutable::parse($row->next_attempt_at)->isPast())) {
                SendCourtesyRevocationNotice::dispatch($row->id);
            }
        }

        $this->info("Revogações efetivadas: {$count}.");

        return self::SUCCESS;
    }
}
