<?php

namespace App\Domain\Sales;

/**
 * Atribuição de campanha recebida do navegador. Só chaves conhecidas,
 * tamanho limitado e sem caracteres de controle. Valores que parecem dados
 * pessoais (e-mail, telefone) são descartados: UTMs não podem carregar PII.
 * Identificadores de clique só são guardados com consentimento de publicidade.
 */
final class Attribution
{
    public const UTM_KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];

    public const CLICK_ID_KEYS = ['gclid', 'gbraid', 'wbraid', 'fbclid'];

    private const UTM_MAX = 100;

    private const CLICK_ID_MAX = 255;

    private const PATH_MAX = 200;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    public static function sanitize(array $input, bool $advertisingConsent): array
    {
        $clean = [];

        foreach (self::UTM_KEYS as $key) {
            $value = self::text($input[$key] ?? null, self::UTM_MAX);
            if ($value !== null && ! self::looksPersonal($value)) {
                $clean[$key] = mb_strtolower($value);
            }
        }

        if ($advertisingConsent) {
            foreach (self::CLICK_ID_KEYS as $key) {
                $value = self::text($input[$key] ?? null, self::CLICK_ID_MAX);
                if ($value !== null && preg_match('/^[A-Za-z0-9._\-]+$/', $value) === 1) {
                    $clean[$key] = $value;
                }
            }
        }

        $path = self::text($input['landing_path'] ?? null, self::PATH_MAX);
        if ($path !== null && preg_match('#^/[A-Za-z0-9/_\-.]*$#', $path) === 1) {
            $clean['landing_path'] = $path;
        }

        $referrer = self::text($input['referrer_host'] ?? null, 120);
        if ($referrer !== null && preg_match('/^[a-z0-9.\-]+$/i', $referrer) === 1) {
            $clean['referrer_host'] = mb_strtolower($referrer);
        }

        return $clean;
    }

    /** @param  array<string, mixed>  $input */
    public static function consent(array $input): array
    {
        return [
            'analytics' => ($input['analytics'] ?? false) === true,
            'advertising' => ($input['advertising'] ?? false) === true,
        ];
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '');

        return $value === '' || mb_strlen($value) > $max ? null : $value;
    }

    private static function looksPersonal(string $value): bool
    {
        // E-mail, telefone formatado ((51) 99999-1234, +55 51 ...) ou CPF formatado.
        // Números puros ficam: IDs de campanha das plataformas e datas são numéricos.
        return str_contains($value, '@')
            || preg_match('/\+\d{2}[\s.\-]?\(?\d{2}\)?|\(\d{2,3}\)\s?\d{4,5}[\s.\-]?\d{4}|\b\d{4,5}-\d{4}\b/', $value) === 1
            || preg_match('/\b\d{3}\.\d{3}\.\d{3}-\d{2}\b/', $value) === 1;
    }
}
