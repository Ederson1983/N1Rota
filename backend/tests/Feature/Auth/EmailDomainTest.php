<?php

namespace Tests\Feature\Auth;

use App\Domain\Identity\EmailDomain;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Cadastro e contratação recusam e-mail cujo domínio não recebe mensagens
 * (ex.: "gmail.coml"), em vez de criar uma conta presa na confirmação.
 */
final class EmailDomainTest extends TestCase
{
    use RefreshTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerCommercialRegistration();

        config(['n1rota.auth.check_email_domain' => true]);
        // Resolução simulada: só "gmail.com" recebe e-mail.
        $this->app->instance(EmailDomain::class, new class extends EmailDomain
        {
            public function acceptsMail(string $email): bool
            {
                return str_ends_with($email, '@gmail.com');
            }
        });
    }

    public function test_registration_with_mistyped_domain_is_refused_without_creating_an_account(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload('motorista@gmail.coml'))
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'Confira o e-mail: o domínio informado não recebe mensagens (erro de digitação?).');

        $this->assertSame(0, DB::table('core.users')->where('email', 'motorista@gmail.coml')->count());
    }

    public function test_registration_with_valid_domain_still_works(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload('motorista@gmail.com'))->assertCreated();
    }

    public function test_checkout_intent_also_refuses_mistyped_domain(): void
    {
        $this->fromSpa()->postJson('/api/v1/sales/intents', ['name' => 'Bruno', 'email' => 'bruno@gmail.coml', 'accept_terms' => true])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.email.0', 'Confira o e-mail: o domínio informado não recebe mensagens (erro de digitação?).');
    }

    public function test_dns_outage_or_slowness_never_blocks_registration(): void
    {
        // Resolvedor fora: nada resolve, nem o domínio de controle → aceita.
        $down = new class extends EmailDomain
        {
            protected function has(string $host, string $type): bool
            {
                return false;
            }
        };
        config(['n1rota.auth.email_dns_slow_ms' => 60000]);
        $this->assertTrue($down->acceptsMail('ana@gmail.com'));

        // Primeira consulta falhou "devagar" (limite 0 ms) → aceita sem novas consultas.
        $slow = new class extends EmailDomain
        {
            public int $calls = 0;

            protected function has(string $host, string $type): bool
            {
                $this->calls++;

                return false;
            }
        };
        config(['n1rota.auth.email_dns_slow_ms' => 0]);
        $this->assertTrue($slow->acceptsMail('ana@gmail.coml'));
        $this->assertSame(1, $slow->calls);

        // DNS saudável e rápido: domínio inexistente é recusado.
        $healthy = new class extends EmailDomain
        {
            protected function has(string $host, string $type): bool
            {
                return $host === 'gmail.com.';
            }
        };
        config(['n1rota.auth.email_dns_slow_ms' => 60000]);
        $this->assertFalse($healthy->acceptsMail('ana@gmail.coml'));
        $this->assertTrue($healthy->acceptsMail('ana@gmail.com'));
    }

    public function test_real_resolver_is_skipped_when_disabled(): void
    {
        config(['n1rota.auth.check_email_domain' => false]);

        $this->assertTrue((new EmailDomain)->acceptsMail('qualquer@dominio-inexistente.invalid'));
    }

    /** @return array<string, string> */
    private function payload(string $email): array
    {
        return ['name' => 'Ana', 'email' => $email, 'password' => 'senhaBoa123', 'password_confirmation' => 'senhaBoa123', 'profile_type' => 'owner'];
    }
}
