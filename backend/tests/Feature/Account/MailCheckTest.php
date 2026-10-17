<?php

namespace Tests\Feature\Account;

use Tests\TestCase;

/** n1rota:mail:check: diagnostica o SMTP sem enviar e-mail e sem expor credenciais. */
final class MailCheckTest extends TestCase
{
    public function test_non_smtp_mailer_is_skipped(): void
    {
        config(['mail.default' => 'array']);

        $this->artisan('n1rota:mail:check')->expectsOutputToContain('não é SMTP')->assertSuccessful();
    }

    public function test_unresolvable_host_fails_without_exposing_credentials(): void
    {
        config([
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => 'smtp.dominio-inexistente.invalid',
            'mail.mailers.smtp.port' => 587,
            'mail.mailers.smtp.username' => 'usuario-secreto',
            'mail.mailers.smtp.password' => 'senha-secreta-123',
        ]);

        $this->artisan('n1rota:mail:check')
            ->expectsOutputToContain('DNS: não foi possível resolver')
            ->doesntExpectOutputToContain('senha-secreta-123')
            ->doesntExpectOutputToContain('usuario-secreto')
            ->assertFailed();
    }
}
