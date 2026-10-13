<?php

namespace App\Domain\Privacy\Actions;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Privacy\Models\PrivacyRequest;
use Illuminate\Support\Facades\DB;

/**
 * Segunda etapa: o link do e-mail confirma a exclusão. A conta deixa de dar
 * acesso imediatamente (sessões encerradas); o apagamento dos dados segue a
 * política de retenção configurada (ProcessAccountDeletion).
 */
final class ConfirmAccountDeletion
{
    /** @return bool falso para token inválido, expirado ou já usado */
    public function handle(#[\SensitiveParameter] string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $request = PrivacyRequest::query()
                ->where('token_hash', PrivacyRequest::hashToken($token))
                ->where('type', PrivacyRequest::TYPE_DELETION)
                ->where('status', PrivacyRequest::PENDING)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->expires_at?->isPast()) {
                return false;
            }

            $days = config('n1rota.privacy.erase_after_days');

            $request->forceFill([
                'status' => PrivacyRequest::CONFIRMED,
                'confirmed_at' => now(),
                'token_hash' => null,
                'scheduled_for' => $days === null ? null : now()->addDays($days),
                'note' => $days === null ? 'Aguardando definição do prazo de retenção.' : null,
            ])->save();

            $user = $request->user;
            $user->status = UserStatus::DeletionRequested;
            $user->save();

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            return true;
        });
    }
}
