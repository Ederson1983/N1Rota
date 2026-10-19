<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Redefinição de senha pelo token enviado por e-mail.
 *
 * O password broker valida o token (hash no banco, expiração) e o apaga
 * após o uso. Toda sessão aberta do usuário é encerrada: quem pediu a troca
 * pode estar justamente tirando um invasor da conta.
 */
final class ResetUserPassword
{
    /** @return bool falso para token inválido, expirado, já usado ou e-mail sem conta */
    public function handle(string $email, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): bool
    {
        if (User::query()->where('email', $email)->first()?->isPendingCommercialActivation()) {
            return false;
        }
        $status = Password::broker()->reset(
            ['email' => $email, 'token' => $token, 'password' => $password],
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                ]);

                // O link chegou ao e-mail: a posse do endereço está comprovada.
                if (! $user->hasVerifiedEmail()) {
                    $user->email_verified_at = now();
                }

                $user->save();
                $this->endSessionsOf($user);

                event(new PasswordReset($user));
            },
        );

        return $status === Password::PASSWORD_RESET;
    }

    private function endSessionsOf(User $user): void
    {
        // Com outros drivers, o AuthenticateSession do Sanctum encerra as
        // sessões cujo hash de senha não confere mais.
        if (config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
        }
    }
}
