<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

/**
 * Diagnóstico do e-mail SEM enviar mensagem: resolve o host, abre a conexão,
 * negocia TLS e autentica no servidor SMTP. Comprova que o SMTP aceita a
 * conexão e as credenciais; não comprova entrega (isso só o provedor mostra).
 * Nunca imprime usuário nem senha.
 */
final class CheckMailTransport extends Command
{
    protected $signature = 'n1rota:mail:check';

    protected $description = 'Testa DNS, conexão, TLS e autenticação do SMTP sem enviar e-mail';

    public function handle(): int
    {
        $mailer = (string) config('mail.default');
        $host = (string) config("mail.mailers.{$mailer}.host");
        $port = (int) config("mail.mailers.{$mailer}.port");

        if (config("mail.mailers.{$mailer}.transport") !== 'smtp') {
            $this->warn("Mailer \"{$mailer}\" não é SMTP: nada a testar.");

            return self::SUCCESS;
        }

        $resolved = gethostbynamel($host);
        if ($resolved === false) {
            $this->error("DNS: não foi possível resolver {$host} (sem rota/DNS para fora do contêiner?).");

            return self::FAILURE;
        }
        $this->line("DNS: {$host} resolvido.");

        $transport = Mail::mailer($mailer)->getSymfonyTransport();
        if (! $transport instanceof SmtpTransport) {
            $this->error('Transporte inesperado: '.$transport::class);

            return self::FAILURE;
        }

        try {
            // Conecta, EHLO, STARTTLS e AUTH (quando há credenciais). Nenhuma mensagem é enviada.
            $transport->start();
            $auth = (string) config("mail.mailers.{$mailer}.username") !== '' ? 'autenticação aceita' : 'sem credenciais configuradas';
            $this->info("SMTP: conexão e handshake aceitos por {$host}:{$port} (TLS quando oferecido pelo servidor; {$auth}).");
            $transport->stop();
        } catch (Throwable $exception) {
            $this->error('SMTP: '.$this->withoutSecrets($exception->getMessage()));

            return self::FAILURE;
        }

        $from = (string) config('mail.from.address');
        $this->line('Remetente configurado no domínio: '.(str_contains($from, '@') ? substr($from, strpos($from, '@') + 1) : '(não definido)'));
        $this->line('Entrega efetiva: confirme no painel do provedor (registros de envio).');

        return self::SUCCESS;
    }

    private function withoutSecrets(string $message): string
    {
        foreach (['username', 'password'] as $key) {
            $value = (string) config("mail.mailers.smtp.{$key}");
            if ($value !== '') {
                $message = str_replace($value, '***', $message);
            }
        }

        return $message;
    }
}
