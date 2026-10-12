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
    /** Parâmetros de rota que identificam registros por UUID. */
    private const UUID_ROUTE_PARAMETERS = ['profile', 'earning', 'operating_expense', 'personal_expense', 'debt', 'rental_payment', 'maintenance_record'];

    private const UUID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function register(): void
    {
        // "scoped": descartado ao fim de cada requisição/job (sem contexto residual).
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        Password::defaults(
            fn () => Password::min(config('n1rota.auth.password_min_length'))->letters()->numbers(),
        );

        // IDs malformados resultam em 404 sem chegar ao banco.
        foreach (self::UUID_ROUTE_PARAMETERS as $parameter) {
            Route::pattern($parameter, self::UUID_PATTERN);
        }

        Route::pattern('number', '[0-9]{1,3}');

        $this->configureRateLimiting();
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower((string) $request->input('email'));

            return Limit::perMinute(config('n1rota.auth.login_attempts_per_minute'))->by($email.'|'.$request->ip());
        });

        RateLimiter::for(
            'register',
            fn (Request $request) => Limit::perHour(config('n1rota.auth.registrations_per_hour'))->by($request->ip()),
        );
    }
}
