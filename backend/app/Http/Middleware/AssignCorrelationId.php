<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gera um identificador por requisição, devolvido no header e no corpo dos
 * erros e anexado aos logs. Gerado no servidor: não reutiliza valor do cliente.
 */
final class AssignCorrelationId
{
    public const HEADER = 'X-Correlation-Id';

    public const CONTEXT_KEY = 'correlation_id';

    public function handle(Request $request, Closure $next): Response
    {
        $correlationId = (string) Str::uuid();

        Context::add(self::CONTEXT_KEY, $correlationId);

        $response = $next($request);
        $response->headers->set(self::HEADER, $correlationId);

        return $response;
    }
}
