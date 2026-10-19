<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\Database\RlsAudit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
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
            // Caixa de testes local (Mailpit) retém as mensagens: ninguém as recebe.
            'SMTP fora da caixa de testes local (MAIL_HOST)' => ! in_array((string) config('mail.mailers.smtp.host'), ['127.0.0.1', 'localhost', 'mailpit', ''], true)
                || config('mail.default') !== 'smtp',
            'Remetente de e-mail definido' => filled(config('mail.from.address')),
            'Confirmação de e-mail obrigatória' => (bool) config('n1rota.auth.require_verified_email'),
            'Provedor de pagamento simulado desligado' => config('n1rota.billing.gateway') !== 'simulated',
            // Exigir assinatura sem provedor real bloquearia todos os motoristas.
            'Cobrança só exigida com provedor de pagamento configurado' => ! config('n1rota.billing.enforce') || filled(config('n1rota.billing.gateway')),
        ];

        try {
            $checks['RLS efetivo para a role de runtime'] = $audit->run()['problems'] === [];
        } catch (Throwable) {
            $checks['RLS efetivo para a role de runtime (banco acessível)'] = false;
        }

        $failures = array_keys(array_filter($checks, fn (bool $ok) => ! $ok));
        $this->pendingForSales();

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

    /**
     * Pendências que não impedem subir o sistema, mas impedem vender: são
     * informadas (nunca falham o deploy) para não serem tratadas como concluídas.
     */
    private function pendingForSales(): void
    {
        try {
            $published = DB::table('legal.documents')->where('status', 'published')->pluck('type')->all();
        } catch (Throwable) {
            $published = null;
        }

        $asaas = (array) config('n1rota.billing.asaas');
        $plan = null;
        try {
            $plan = DB::table('billing.plans')->where('status', 'active')->where('is_test', false)->exists();
        } catch (Throwable) {
        }

        $items = [
            'Provedor de pagamento real configurado (N1ROTA_BILLING_GATEWAY)' => filled(config('n1rota.billing.gateway')) && config('n1rota.billing.gateway') !== 'simulated',
            // Só nomes e formato: o valor das credenciais nunca é exibido.
            'Asaas: chave de produção (N1ROTA_ASAAS_API_KEY, $aact_prod_)' => ($asaas['production'] ?? false) && str_starts_with((string) ($asaas['api_key'] ?? ''), '$aact_prod_'),
            'Asaas: token do webhook de produção (N1ROTA_ASAAS_WEBHOOK_TOKEN)' => ($asaas['production'] ?? false) && strlen((string) ($asaas['webhook_token'] ?? '')) >= 32,
            'Plano comercial ativo' => $plan === true,
            'Cobranças reais autorizadas (N1ROTA_BILLING_CHARGES_ENABLED)' => config('n1rota.billing.charges_enabled') === true,
            'Cobrança exigida dos motoristas (N1ROTA_BILLING_ENFORCE)' => (bool) config('n1rota.billing.enforce'),
            'Termos de Uso publicados no painel' => $published !== null && in_array('terms_of_use', $published, true),
            'Política de Privacidade publicada no painel' => $published !== null && in_array('privacy_policy', $published, true),
            'Contrato de Assinatura publicado no painel' => $published !== null && in_array('subscription_contract', $published, true),
            'Prazo de apagamento após exclusão definido (N1ROTA_DELETION_ERASE_AFTER_DAYS)' => config('n1rota.privacy.erase_after_days') !== null,
        ];

        $this->table(['Pendência para vender', 'Situação'], array_map(
            fn (string $name, bool $ok) => [$name, $ok ? 'ok' : 'pendente'],
            array_keys($items),
            $items,
        ));
    }
}
