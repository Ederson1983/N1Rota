<?php

namespace App\Rules;

use App\Domain\Identity\EmailDomain;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** O domínio do e-mail informado recebe mensagens (MX ou A/AAAA). */
final class AcceptsMail implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && str_contains($value, '@') && ! app(EmailDomain::class)->acceptsMail($value)) {
            $fail('Confira o e-mail: o domínio informado não recebe mensagens (erro de digitação?).');
        }
    }
}
