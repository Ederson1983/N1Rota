<?php

namespace App\Providers;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /** Tentativas de login por e-mail + IP, por minuto. */
    private const LOGIN_ATTEMPTS_PER_MINUTE = 5;

    /** Cadastros por IP, por hora. */
    private const REGISTRATIONS_PER_HOUR = 10;

    /** Comprimento mínimo de senha (política provisória, ver ADR-0003). */
    private const PASSWORD_MIN_LENGTH = 8;

    /** Parâmetros de rota que identificam registros por UUID. */
    private const UUID_ROUTE_PARAMETERS = ['profile', 'earning'];

    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function register(): void
    {
        // "scoped": descartado ao fim de cada requisição/job (sem contexto residual).
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(fn () => Password::min(self::PASSWORD_MIN_LENGTH)->letters()->numbers());

        // IDs malformados resultam em 404 sem chegar ao banco.
        foreach (self::UUID_ROUTE_PARAMETERS as $parameter) {
            Route::pattern($parameter, self::UUID_PATTERN);
        }

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower((string) $request->input('email'));

            return Limit::perMinute(self::LOGIN_ATTEMPTS_PER_MINUTE)->by($email.'|'.$request->ip());
        });

        RateLimiter::for(
            'register',
            fn (Request $request) => Limit::perHour(self::REGISTRATIONS_PER_HOUR)->by($request->ip()),
        );
    }
}
