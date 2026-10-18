<?php

namespace App\Domain\Identity;

/**
 * Telefone brasileiro com DDD (fixo ou celular), guardado em E.164 (+55...).
 *
 * Aceita a digitação livre (parênteses, espaços, hífen, +55 opcional). Celular:
 * 11 dígitos com 9 após o DDD. Fixo: 10 dígitos começando por 2 a 5. Uso
 * exclusivo de contato com o titular; nunca para publicidade ou envio automático.
 */
final class BrazilianPhone
{
    /** DDDs em uso no Brasil (Anatel). */
    private const AREA_CODES = [
        11, 12, 13, 14, 15, 16, 17, 18, 19, 21, 22, 24, 27, 28, 31, 32, 33, 34, 35, 37, 38,
        41, 42, 43, 44, 45, 46, 47, 48, 49, 51, 53, 54, 55, 61, 62, 63, 64, 65, 66, 67, 68, 69,
        71, 73, 74, 75, 77, 79, 81, 82, 83, 84, 85, 86, 87, 88, 89, 91, 92, 93, 94, 95, 96, 97, 98, 99,
    ];

    /** E.164 (+55DDDNÚMERO) ou null quando não é um telefone brasileiro válido. */
    public static function normalize(string $input): ?string
    {
        if (preg_match('/[^\d\s().+\-]/', $input) === 1) {
            return null;
        }

        $digits = (string) preg_replace('/\D/', '', $input);
        // Prefixo de discagem nacional (0 antes do DDD).
        if (! str_starts_with(trim($input), '+') && str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }
        if (str_starts_with(trim($input), '+') || strlen($digits) > 11) {
            if (! str_starts_with($digits, '55')) {
                return null;
            }
            $digits = substr($digits, 2);
        }

        $length = strlen($digits);
        if ($length !== 10 && $length !== 11) {
            return null;
        }
        if (! in_array((int) substr($digits, 0, 2), self::AREA_CODES, true)) {
            return null;
        }

        $first = $digits[2];
        $valid = $length === 11 ? $first === '9' : in_array($first, ['2', '3', '4', '5'], true);

        return $valid ? '+55'.$digits : null;
    }

    /** Celular (pode ter WhatsApp): E.164 com 9 após o DDD. */
    public static function isMobile(?string $e164): bool
    {
        return is_string($e164) && preg_match('/^\+55[1-9][1-9]9\d{8}$/', $e164) === 1;
    }

    /** Link de conversa do WhatsApp, só para celular. */
    public static function whatsappUrl(?string $e164): ?string
    {
        return self::isMobile($e164) ? 'https://wa.me/'.substr((string) $e164, 1) : null;
    }
}
