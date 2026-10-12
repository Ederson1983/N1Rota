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
