<?php

namespace App\Domain\Identity;

/**
 * O domínio do e-mail pode receber mensagens? (registro MX ou, na falta dele,
 * A/AAAA, como faz a entrega SMTP). Evita contas presas na confirmação por
 * erro de digitação no domínio (ex.: "gmail.coml").
 *
 * Falha ou lentidão do DNS do próprio servidor nunca bloqueia o cadastro:
 * - a primeira consulta que falhar depois de n1rota.auth.email_dns_slow_ms é
 *   tratada como DNS indisponível (aceita, sem novas consultas);
 * - se nem um domínio conhecido resolve, o resolvedor está fora (aceita).
 * O tempo de cada consulta é limitado no contêiner (compose: dns_opt).
 */
class EmailDomain
{
    public function acceptsMail(string $email): bool
    {
        if (! config('n1rota.auth.check_email_domain')) {
            return true;
        }

        $domain = mb_strtolower(trim((string) substr((string) strrchr($email, '@'), 1)), 'UTF-8');
        if ($domain === '') {
            return false;
        }

        $host = (function_exists('idn_to_ascii') ? (idn_to_ascii($domain) ?: $domain) : $domain).'.';
        $started = hrtime(true);

        if ($this->has($host, 'MX')) {
            return true;
        }

        if ((hrtime(true) - $started) / 1e6 >= (int) config('n1rota.auth.email_dns_slow_ms')) {
            return true;
        }

        return $this->has($host, 'A') || $this->has($host, 'AAAA') || ! $this->has('gmail.com.', 'MX');
    }

    protected function has(string $host, string $type): bool
    {
        return checkdnsrr($host, $type);
    }
}
