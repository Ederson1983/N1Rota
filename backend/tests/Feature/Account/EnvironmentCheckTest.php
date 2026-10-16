<?php

namespace Tests\Feature\Account;

use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** n1rota:env:check: bloqueia configurações que deixariam a produção sem funcionar. */
final class EnvironmentCheckTest extends TestCase
{
    use RefreshTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->detectEnvironment(fn () => 'production');
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'app.debug' => false,
            'app.url' => 'https://n1rota.nissitec.com.br',
            'n1rota.frontend_url' => 'https://n1rota.nissitec.com.br',
            'session.secure' => true,
            'session.encrypt' => true,
            'n1rota.database.private_network' => true,
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.provedor.example',
            'mail.from.address' => 'nao-responda@n1rota.nissitec.com.br',
            'n1rota.billing.gateway' => null,
            'n1rota.billing.enforce' => false,
        ]);
    }

    public function test_production_ready_configuration_passes_and_lists_sales_pendencies(): void
    {
        $this->artisan('n1rota:env:check')
            ->expectsOutputToContain('Provedor de pagamento real configurado')
            ->expectsOutputToContain('Configuração adequada para production.')
            ->assertSuccessful();
    }

    public function test_local_mailbox_as_smtp_fails_in_production(): void
    {
        // Mailpit retém as mensagens: cadastro e ativação nunca chegariam ao cliente.
        config(['mail.mailers.smtp.host' => '127.0.0.1']);

        $this->artisan('n1rota:env:check')->assertFailed();
    }

    public function test_requiring_subscription_without_payment_provider_fails(): void
    {
        config(['n1rota.billing.enforce' => true]);

        $this->artisan('n1rota:env:check')->assertFailed();
    }

    public function test_development_mailbox_is_never_exposed_outside_local(): void
    {
        $this->assertNull($this->mailboxFor('production'));
        $this->assertSame('http://127.0.0.1:54326', $this->mailboxFor('local'));
    }

    private function mailboxFor(string $environment): ?string
    {
        $previous = [getenv('APP_ENV'), getenv('N1ROTA_DEV_MAILBOX_URL')];
        putenv("APP_ENV={$environment}");
        putenv('N1ROTA_DEV_MAILBOX_URL=http://127.0.0.1:54326');
        $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $environment;
        $_ENV['N1ROTA_DEV_MAILBOX_URL'] = $_SERVER['N1ROTA_DEV_MAILBOX_URL'] = 'http://127.0.0.1:54326';

        try {
            return (require base_path('config/n1rota.php'))['dev_mailbox_url'];
        } finally {
            putenv('APP_ENV='.($previous[0] ?: 'testing'));
            $_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = $previous[0] ?: 'testing';
            putenv('N1ROTA_DEV_MAILBOX_URL'.($previous[1] === false ? '' : '='.$previous[1]));
            unset($_ENV['N1ROTA_DEV_MAILBOX_URL'], $_SERVER['N1ROTA_DEV_MAILBOX_URL']);
        }
    }
}
