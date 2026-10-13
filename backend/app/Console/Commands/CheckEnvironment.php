<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\Database\RlsAudit;
use Illuminate\Console\Command;
use Throwable;

/**
 * Valida a configuração antes de subir homologação ou produção: segredos
 * presentes, debug desligado, cookies seguros, TLS no banco, identidades
 * separadas, e-mail real e ausência do provedor de pagamento simulado.
 * Em local/testing, apenas informa. Nunca imprime valores de segredos.
 */
final class CheckEnvironment extends Command
{
    protected $signature = 'n1rota:env:check';

    protected $description = 'Valida a configuração do ambiente (homologação/produção)';

    public function handle(RlsAudit $audit): int
    {
        $strict = ! app()->environment(['local', 'testing']);
        $runtime = config('database.connections.'.config('n1rota.database.runtime_connection'));
        $migrations = config('database.connections.'.config('n1rota.database.migrations_connection'));

        $checks = [
            'APP_KEY definido' => filled(config('app.key')),
            'APP_DEBUG desligado' => ! config('app.debug'),
            'APP_URL e FRONTEND_URL com HTTPS' => str_starts_with((string) config('app.url'), 'https://') && str_starts_with((string) config('n1rota.frontend_url'), 'https://'),
            'Cookie de sessão seguro (SESSION_SECURE_COOKIE)' => (bool) config('session.secure'),
            'Sessão criptografada' => (bool) config('session.encrypt'),
            // Na stack Docker o banco não sai da rede interna (sem porta publicada).
            'PostgreSQL com TLS ou em rede privada (DB_SSLMODE / N1ROTA_DB_PRIVATE_NETWORK)' => in_array($runtime['sslmode'] ?? null, ['require', 'verify-ca', 'verify-full'], true)
                || (bool) config('n1rota.database.private_network'),
            'Senha da identidade de runtime definida' => filled($runtime['password'] ?? null),
            'Identidades de runtime e migrations distintas' => ($runtime['username'] ?? null) !== ($migrations['username'] ?? null),
            'E-mail transacional real (MAIL_MAILER não é log/array)' => ! in_array(config('mail.default'), ['log', 'array'], true),
            'Remetente de e-mail definido' => filled(config('mail.from.address')),
            'Confirmação de e-mail obrigatória' => (bool) config('n1rota.auth.require_verified_email'),
            'Provedor de pagamento simulado desligado' => config('n1rota.billing.gateway') !== 'simulated',
        ];

        try {
            $checks['RLS efetivo para a role de runtime'] = $audit->run()['problems'] === [];
        } catch (Throwable) {
            $checks['RLS efetivo para a role de runtime (banco acessível)'] = false;
        }

        $failures = array_keys(array_filter($checks, fn (bool $ok) => ! $ok));

        $this->table(['Verificação', 'Situação'], array_map(
            fn (string $name, bool $ok) => [$name, $ok ? 'ok' : ($strict ? 'FALHA' : 'atenção (local)')],
            array_keys($checks),
            $checks,
        ));

        if ($failures === []) {
            $this->info('Configuração adequada para '.app()->environment().'.');

            return self::SUCCESS;
        }

        if (! $strict) {
            $this->warn('Ambiente '.app()->environment().': itens acima só são exigidos em homologação e produção.');

            return self::SUCCESS;
        }

        $this->error(count($failures).' verificação(ões) falharam.');

        return self::FAILURE;
    }
}
