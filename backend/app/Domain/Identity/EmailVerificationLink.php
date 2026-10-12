<?php

namespace App\Domain\Identity;

use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Link de confirmação de e-mail: assinatura HMAC (APP_KEY) com validade
 * curta sobre o id do usuário e o hash do e-mail. Trocar o e-mail invalida
 * links anteriores; o link aponta para o SPA, que o envia à API.
 */
final class EmailVerificationLink
{
    public const ROUTE = 'api.v1.auth.email.verify';

    public function for(User $user): string
    {
        $signed = URL::temporarySignedRoute(
            self::ROUTE,
            now()->addMinutes(config('n1rota.auth.verification_link_minutes')),
            ['id' => $user->getKey(), 'hash' => self::hashOf($user)],
            absolute: false,
        );

        parse_str((string) parse_url($signed, PHP_URL_QUERY), $query);

        return config('n1rota.frontend_url').'/verificar-email?'.http_build_query([
            'id' => $user->getKey(),
            'hash' => self::hashOf($user),
            'expires' => $query['expires'] ?? '',
            'signature' => $query['signature'] ?? '',
        ]);
    }

    /** Assinatura válida, não expirada e emitida para o e-mail atual do usuário. */
    public function isValidFor(Request $request, User $user): bool
    {
        return URL::hasValidSignature($request, absolute: false)
            && hash_equals(self::hashOf($user), (string) $request->route('hash'));
    }

    private static function hashOf(User $user): string
    {
        return sha1($user->getEmailForVerification());
    }
}
