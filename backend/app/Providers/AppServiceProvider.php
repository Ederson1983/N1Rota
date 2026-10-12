<?php

namespace App\Providers;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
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
        $this->useMigrationIdentityForSchemaCommands();
    }

    /**
     * migrate, db:seed e afins rodam com a identidade dona do schema; a
     * aplicação continua com a de runtime (ADR-0007). A conexão padrão é
     * restaurada ao fim do comando (relevante nos testes, que migram em processo).
     */
    private function useMigrationIdentityForSchemaCommands(): void
    {
        $previous = [];

        Event::listen(CommandStarting::class, function (CommandStarting $event) use (&$previous): void {
            if (! in_array($event->command, config('n1rota.database.schema_commands'), true)) {
                return;
            }

            $previous[] = config('database.default');
            config(['database.default' => config('n1rota.database.migrations_connection')]);
        });

        Event::listen(CommandFinished::class, function (CommandFinished $event) use (&$previous): void {
            if (in_array($event->command, config('n1rota.database.schema_commands'), true) && $previous !== []) {
                config(['database.default' => array_pop($previous)]);
            }
        });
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
