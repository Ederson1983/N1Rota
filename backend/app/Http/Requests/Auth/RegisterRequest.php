<?php

namespace App\Http\Requests\Auth;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\BrazilianPhone;
use App\Domain\Identity\Models\User;
use App\Rules\AcceptsMail;
use App\Rules\BrazilianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class RegisterRequest extends FormRequest
{
    private const MAX_PASSWORD_LENGTH = 128;

    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'email' => mb_strtolower(trim((string) $this->input('email'))),
            'phone' => is_string($this->input('phone')) ? trim($this->input('phone')) : $this->input('phone'),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:254', new AcceptsMail, Rule::unique(User::class, 'email')],
            'password' => ['required', 'string', 'confirmed', 'max:'.self::MAX_PASSWORD_LENGTH, Password::defaults()],
            'profile_type' => ['required', Rule::enum(ProfileType::class)],
            'phone' => ['nullable', 'string', 'max:30', new BrazilianPhoneNumber],
            // Origem da campanha (opcional) não é validada aqui: nunca pode impedir o
            // cadastro. Valor malformado é ignorado em campaign() e saneado por Attribution.
        ];
    }

    /**
     * Origem da campanha enviada pelo navegador: só um objeto com textos simples
     * é aproveitado (o resto é descartado em silêncio, sem afetar o cadastro).
     *
     * @return array<string, string>
     */
    public function campaign(): array
    {
        $raw = $this->input('attribution');

        return is_array($raw) ? array_filter($raw, fn ($value, $key): bool => is_string($key) && is_string($value), ARRAY_FILTER_USE_BOTH) : [];
    }

    /** Telefone opcional já em E.164 (+55...), ou null. */
    public function phone(): ?string
    {
        $phone = $this->validated('phone');

        return is_string($phone) && $phone !== '' ? BrazilianPhone::normalize($phone) : null;
    }

    public function profileType(): ProfileType
    {
        return ProfileType::from($this->validated('profile_type'));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'email' => 'e-mail',
            'password' => 'senha',
            'profile_type' => 'perfil do veículo',
            'phone' => 'telefone/WhatsApp',
        ];
    }
}
