<?php

namespace App\Http\Middleware;

use App\Domain\Billing\Enums\AccessLevel;
use App\Domain\Billing\SubscriptionAccess;
use App\Domain\Evaluation\Models\EvaluationGrant;
use App\Http\ApiProblem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Suspensão parcial (quando a cobrança está habilitada): sem assinatura ativa,
 * passada a tolerância, as operações de escrita (criar, alterar e excluir
 * lançamentos) ficam bloqueadas. Continuam liberados: consultar e exportar
 * (GET), corrigir o cadastro (PUT /account), pedir a exclusão da conta e
 * gerenciar a própria assinatura.
 */
final class RequireWritableSubscription
{
    // A avaliação final do Programa de Avaliação pode ser enviada após o fim do acesso (janela curta).
    private const ALWAYS_ALLOWED_ROUTES = ['api.v1.account.update', 'api.v1.account.deletion-request', 'api.v1.billing.*', 'api.v1.evaluation.*'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isAlwaysAllowed($request)) {
            return $next($request);
        }

        $access = SubscriptionAccess::evaluate(SubscriptionAccess::currentSubscription(), now()->toImmutable(), EvaluationGrant::current());

        if ($access->level !== AccessLevel::Full) {
            throw ApiProblem::subscriptionInactive();
        }

        return $next($request);
    }

    private function isAlwaysAllowed(Request $request): bool
    {
        return ! config('n1rota.billing.enforce')
            || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)
            || $request->routeIs(...self::ALWAYS_ALLOWED_ROUTES);
    }
}
