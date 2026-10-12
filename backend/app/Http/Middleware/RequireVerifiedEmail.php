<?php

namespace App\Http\Middleware;

use App\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dados financeiros só depois de confirmada a posse do e-mail. Responde com
 * código estável para o SPA exibir a tela de confirmação.
 */
final class RequireVerifiedEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (config('n1rota.auth.require_verified_email') && $user !== null && ! $user->hasVerifiedEmail()) {
            throw ApiProblem::emailNotVerified();
        }

        return $next($request);
    }
}
