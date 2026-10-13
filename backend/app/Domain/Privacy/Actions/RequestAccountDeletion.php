<?php

namespace App\Domain\Privacy\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Privacy\Notifications\ConfirmAccountDeletionNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Primeira etapa da exclusão: senha atual + link de confirmação por e-mail,
 * para que nem uma sessão esquecida aberta permita excluir a conta.
 */
final class RequestAccountDeletion
{
    public function handle(User $user, string $tenantId, #[\SensitiveParameter] string $password, ?string $ip): void
    {
        if (! Hash::check($password, $user->getAuthPassword())) {
            throw ValidationException::withMessages(['password' => 'Senha incorreta.']);
        }

        $token = Str::random(64);

        DB::transaction(function () use ($user, $tenantId, $token, $ip): void {
            PrivacyRequest::query()
                ->where('user_id', $user->id)
                ->where('type', PrivacyRequest::TYPE_DELETION)
                ->where('status', PrivacyRequest::PENDING)
                ->update(['status' => PrivacyRequest::EXPIRED, 'note' => 'Substituída por nova solicitação.']);

            PrivacyRequest::create([
                'user_id' => $user->id,
                'tenant_id' => $tenantId,
                'type' => PrivacyRequest::TYPE_DELETION,
                'status' => PrivacyRequest::PENDING,
                'token_hash' => PrivacyRequest::hashToken($token),
                'expires_at' => now()->addMinutes(config('n1rota.privacy.deletion_link_minutes')),
                'ip_address' => $ip,
            ]);
        });

        $user->notify(new ConfirmAccountDeletionNotification($token));
    }
}
