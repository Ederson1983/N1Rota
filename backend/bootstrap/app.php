<?php

use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Http\ApiErrorResponse;
use App\Http\ApiProblem;
use App\Http\Middleware\AssignCorrelationId;
use App\Http\Middleware\ResolveTenantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Psr\Log\LogLevel;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(AssignCorrelationId::class);

        // Sessão + CSRF para as requisições do SPA React (Sanctum SPA).
        $middleware->statefulApi();

        // Atrás do proxy de borda (Caddy → nginx): IP real do cliente e HTTPS.
        // TRUSTED_PROXIES lista as faixas da rede interna (ex.: 172.16.0.0/12).
        if (filled(env('TRUSTED_PROXIES'))) {
            $middleware->trustProxies(at: array_map('trim', explode(',', (string) env('TRUSTED_PROXIES'))));
        }

        // Visitante sem sessão: na API, 401 em JSON (nunca redireciona); fora dela,
        // a tela de login do SPA. Sem isto o Laravel procura a rota "login", que
        // não existe aqui, e responde 500 a quem não envia Accept: application/json.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/entrar');

        $middleware->alias(['tenant' => ResolveTenantContext::class]);

        // O tenant precisa estar resolvido antes do route model binding.
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ResolveTenantContext::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->level(TenantContextUnavailable::class, LogLevel::WARNING);
        // Erros de domínio esperados (e-mail não confirmado, link expirado...).
        $exceptions->dontReport(ApiProblem::class);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            return ApiErrorResponse::shouldHandle($request)
                ? ApiErrorResponse::from($exception)
                : null;
        });
    })->create();
