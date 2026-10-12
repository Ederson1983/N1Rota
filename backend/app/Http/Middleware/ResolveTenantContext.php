<?php

namespace App\Http\Middleware;

use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Define o tenant autorizado da requisição a partir do usuário autenticado.
 * Deve executar após a autenticação e antes do route model binding, para que
 * os models resolvidos pela rota já estejam sob o escopo do tenant.
 *
 * A requisição inteira roda numa transação com app.tenant_id local (RLS,
 * ADR-0007). Respostas de erro desfazem a transação: o pipeline do Laravel
 * converte exceções em resposta antes de chegarem aqui.
 */
final class ResolveTenantContext
{
    public const SESSION_KEY = 'tenancy.current_tenant_id';

    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly TenantContext $context,
        private readonly TenantTransaction $transaction,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $session = $request->hasSession() ? $request->session() : null;

        $membership = $user === null
            ? null
            : $this->resolver->resolveFor($user, $session?->get(self::SESSION_KEY));

        if ($membership === null) {
            $session?->forget(self::SESSION_KEY);

            throw TenantContextUnavailable::notResolved();
        }

        $this->context->set($membership->tenant, $membership);
        $session?->put(self::SESSION_KEY, $membership->tenant_id);

        try {
            return $this->transaction->run(
                $membership->tenant_id,
                fn (): Response => $next($request),
                fn (Response $response): bool => $this->succeeded($response),
            );
        } finally {
            // A resposta já foi montada dentro do pipeline; limpar aqui evita
            // que processos de longa duração reutilizem o tenant anterior.
            $this->context->clear();
        }
    }

    private function succeeded(Response $response): bool
    {
        $exception = property_exists($response, 'exception') ? $response->exception : null;

        return $exception === null && $response->getStatusCode() < 400;
    }
}
