<?php

namespace App\Providers;

use App\Domain\Billing\Gateway\Asaas\AsaasClient;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Central\BillingEventsObserver;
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

        // Provedor de simulação (local/testing): segredo do webhook vem do ambiente.
        $this->app->bind(SimulatedGateway::class, fn () => new SimulatedGateway(
            (string) config('n1rota.billing.simulated_webhook_secret'),
            (string) $this->app->environment(),
        ));

        // Asaas: credenciais e autorização de cobranças reais só pela configuração.
        $this->app->bind(AsaasClient::class, fn () => new AsaasClient(
            (string) config('n1rota.billing.asaas.api_key'),
            (string) config('n1rota.billing.asaas.base_url'),
            (bool) config('n1rota.billing.asaas.production'),
            config('n1rota.billing.charges_enabled') === true,
        ));
        $this->app->bind(AsaasGateway::class, fn () => new AsaasGateway(
            $this->app->make(AsaasClient::class),
            (string) config('n1rota.billing.asaas.webhook_token'),
            (string) $this->app->environment(),
        ));
    }

    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        // Nissitech Central: fatos do billing vão para a outbox na mesma transação em que são gravados.
        Subscription::created(fn (Subscription $s) => $this->app->make(BillingEventsObserver::class)->subscriptionCreated($s));
        Subscription::updated(fn (Subscription $s) => $this->app->make(BillingEventsObserver::class)->subscriptionUpdated($s));
        PaymentTransaction::created(fn (PaymentTransaction $t) => $this->app->make(BillingEventsObserver::class)->transactionCreated($t));
        PaymentTransaction::updated(fn (PaymentTransaction $t) => $this->app->make(BillingEventsObserver::class)->transactionUpdated($t));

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

    /**
     * Chave do limitador por cliente: HMAC do IP com a chave da aplicação. O
     * cache guarda só esse valor (nunca o IP, nem um md5 do IP, que seria
     * reversível por força bruta) e ele vence com a janela do limite.
     */
    public static function clientKey(Request $request): string
    {
        return substr(hash_hmac('sha256', (string) $request->ip(), (string) config('app.key')), 0, 32);
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $email = mb_strtolower((string) $request->input('email'));

            return Limit::perMinute(config('n1rota.auth.login_attempts_per_minute'))->by($email.'|'.self::clientKey($request));
        });

        RateLimiter::for(
            'register',
            fn (Request $request) => Limit::perHour(config('n1rota.auth.registrations_per_hour'))->by(self::clientKey($request)),
        );

        // Por e-mail e por IP: impede tanto o bombardeio de uma caixa quanto a varredura de endereços.
        RateLimiter::for('password-reset-request', function (Request $request) {
            $perWindow = config('n1rota.auth.password_reset_requests_per_15_minutes');
            $email = mb_strtolower((string) $request->input('email'));

            return [
                Limit::perMinutes(15, $perWindow)->by('email|'.$email),
                Limit::perMinutes(15, $perWindow * 4)->by('ip|'.self::clientKey($request)),
            ];
        });

        RateLimiter::for(
            'password-reset',
            fn (Request $request) => Limit::perMinutes(15, config('n1rota.auth.password_reset_attempts_per_15_minutes'))->by(self::clientKey($request)),
        );

        RateLimiter::for(
            'verification-resend',
            fn (Request $request) => Limit::perMinutes(10, config('n1rota.auth.verification_resends_per_10_minutes'))->by((string) $request->user()?->getAuthIdentifier()),
        );

        RateLimiter::for('verification-link', fn (Request $request) => Limit::perMinute(10)->by(self::clientKey($request)));

        // Navegação do acesso pela Nissitech Central (início e retorno): por cliente, sem e-mail.
        RateLimiter::for('admin-sso', fn (Request $request) => [Limit::perMinute(30)->by('admin-sso|'.self::clientKey($request)), Limit::perHour(300)->by('admin-sso-h|'.self::clientKey($request))]);

        RateLimiter::for('admin-login', function (Request $request) {
            $email = mb_strtolower((string) $request->input('email'));

            return [Limit::perMinute(5)->by('admin|'.$email.'|'.self::clientKey($request)), Limit::perHour(30)->by('admin-ip|'.self::clientKey($request))];
        });

        RateLimiter::for('data-export', fn (Request $request) => Limit::perHour(config('n1rota.privacy.exports_per_hour'))->by((string) $request->user()?->getAuthIdentifier()));
        // PDF é gerado no servidor (CPU): limite por usuário.
        // Ações do painel que alteram dados (cancelamentos, simulações, planos, observações).
        RateLimiter::for('admin-action', fn (Request $request) => Limit::perMinute(30)->by('admin|'.$request->user('admin')?->getAuthIdentifier()));
        RateLimiter::for('billing-action', fn (Request $request) => Limit::perMinute(6)->by((string) $request->user()?->getAuthIdentifier()));
        RateLimiter::for('evaluation-feedback', fn (Request $request) => Limit::perHour(config('n1rota.evaluation.feedback_per_hour'))->by('evaluation|'.$request->user()?->getAuthIdentifier()));
        RateLimiter::for('report-pdf', fn (Request $request) => Limit::perMinute(10)->by((string) $request->user()?->getAuthIdentifier()));

        RateLimiter::for('billing-webhook', fn (Request $request) => Limit::perMinute(300)->by(self::clientKey($request)));
        RateLimiter::for('central-support-update', fn (Request $request) => Limit::perMinute(300)->by('central|'.self::clientKey($request)));
        RateLimiter::for('support-action', fn (Request $request) => Limit::perMinute(20)->by('support|'.$request->user()?->getAuthIdentifier()));

        // Funil comercial: identificação limitada por IP e por e-mail; consultas e beacon por IP.
        RateLimiter::for('sales-intent', function (Request $request) {
            $email = mb_strtolower(trim((string) $request->input('email')));
            // Sem e-mail (motorista conectado ou formulário incompleto) o limite é por
            // conta ou só por IP — nunca uma chave vazia compartilhada por todos.
            $identity = $email !== '' ? 'email|'.$email : ($request->user() ? 'user|'.$request->user()->getAuthIdentifier() : null);

            return array_values(array_filter([
                Limit::perHour(config('n1rota.sales.intents_per_hour_per_ip'))->by('sales-ip|'.self::clientKey($request)),
                $identity === null ? null : Limit::perHour(5)->by('sales-'.$identity),
            ]));
        });
        RateLimiter::for('sales-checkout', fn (Request $request) => Limit::perMinute(config('n1rota.sales.checkouts_per_minute_per_ip'))->by('sales-checkout|'.self::clientKey($request)));
        RateLimiter::for('sales-public', fn (Request $request) => Limit::perMinute(60)->by('sales-public|'.self::clientKey($request)));
        RateLimiter::for('sales-beacon', fn (Request $request) => Limit::perMinute(30)->by('sales-beacon|'.self::clientKey($request)));
        RateLimiter::for('verification-resend-public', fn (Request $request) => Limit::perMinutes(10, 3)->by('activation-resend|'.self::clientKey($request)));
    }
}
