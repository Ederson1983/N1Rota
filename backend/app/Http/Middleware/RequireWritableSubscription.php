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
 * Sem assinatura ativa (quando a cobrança está habilitada), bloqueia apenas
 * a criação e a alteração de registros financeiros. Continuam liberados, por
 * serem direitos do titular sobre os próprios dados: consultar e exportar
 * (GET), excluir (DELETE), corrigir o cadastro (PUT /account) e gerenciar a
 * própria assinatura.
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
            || in_array($request->method(), ['GET', 'HEAD', 'OPTIONS', 'DELETE'], true)
            || $request->routeIs(...self::ALWAYS_ALLOWED_ROUTES);
    }
}
