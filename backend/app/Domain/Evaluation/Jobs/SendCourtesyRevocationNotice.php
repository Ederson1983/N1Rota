<?php

namespace App\Domain\Evaluation\Jobs;

use App\Domain\Admin\AdminAudit;
use App\Domain\Evaluation\Notifications\CourtesyRevocationNotification;
use App\Domain\Identity\Models\User;
use App\Notifications\Concerns\DeliveredByQueue;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\DB;
use Throwable;

final class SendCourtesyRevocationNotice implements ShouldBeEncrypted, ShouldQueue
{
    use DeliveredByQueue, Dispatchable;

    public function __construct(public readonly string $revocationId) {}

    public function handle(MailChannel $mail, AdminAudit $audit): void
    {
        // A mesma trava das concessões serializa envio, cancelamento e execução.
        // O SMTP não é transacional: se houver queda depois do envio e antes do commit,
        // uma repetição pode reenviar o aviso, mas nunca reduz os 7 dias de proteção.
        DB::transaction(function () use ($mail, $audit): void {
            $row = DB::selectOne('select * from admin.lock_courtesy_revocation(?)', [$this->revocationId]);
            if ($row === null || ! in_array($row->state, ['pending', 'failed', 'executed'], true)
                || $row->notification_status === 'sent' || $row->notification_attempts >= 5
                || ($row->next_attempt_at !== null && CarbonImmutable::parse($row->next_attempt_at)->isFuture())) {
                return;
            }

            $grant = DB::selectOne('select user_id from admin.license_grant(?)', [$row->grant_id]);
            $user = $grant === null ? null : User::query()->find($grant->user_id);
            try {
                // send() retorna null quando o envio é suprimido; isso também é falha.
                $sent = $user !== null && $mail->send($user, new CourtesyRevocationNotification(
                    $row->exception !== null, now()->toImmutable()->addHours(168),
                )) !== null;
            } catch (Throwable) {
                // Não persistir mensagens do transporte, cabeçalhos ou dados sensíveis.
                $sent = false;
            }

            DB::statement('select admin.complete_courtesy_notice(?, ?, ?)', [$row->id, $sent, now()->toImmutable()]);
            $audit->record(null, $sent ? 'system.courtesy_notice_sent' : 'system.courtesy_notice_failed', 'user', $grant?->user_id, [
                'grant_id' => $row->grant_id, 'revocation_id' => $row->id, 'attempt' => $row->notification_attempts + 1,
            ]);
        });
    }
}
