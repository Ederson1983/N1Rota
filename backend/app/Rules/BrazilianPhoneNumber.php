<?php

namespace App\Rules;

use App\Domain\Identity\BrazilianPhone;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/** Telefone fixo ou celular brasileiro com DDD (opcional; vazio é tratado antes). */
final class BrazilianPhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || BrazilianPhone::normalize($value) === null) {
            $fail('Informe um telefone brasileiro com DDD, fixo ou celular. Ex.: (11) 91234-5678.');
        }
    }
}
