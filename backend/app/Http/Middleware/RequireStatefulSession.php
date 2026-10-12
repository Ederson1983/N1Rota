<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Cadastro, login e logout dependem da sessão do SPA (cookie HttpOnly).
 * O Sanctum só inicia sessão para origens em SANCTUM_STATEFUL_DOMAINS; demais
 * origens são recusadas antes de qualquer gravação, evitando, por exemplo,
 * criar uma conta e falhar ao autenticá-la.
 */
final class RequireStatefulSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession()) {
            throw new AccessDeniedHttpException('Origem não autorizada para autenticação por sessão.');
        }

        return $next($request);
    }
}
