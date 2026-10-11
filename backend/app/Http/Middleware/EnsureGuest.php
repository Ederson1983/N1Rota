<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Cadastro e login exigem sessão não autenticada. Na API, responde 409 em
 * vez do redirecionamento HTML do middleware "guest" padrão.
 */
final class EnsureGuest
{
    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::guard('web')->check()) {
            throw new ConflictHttpException('Sessão já autenticada.');
        }

        return $next($request);
    }
}
