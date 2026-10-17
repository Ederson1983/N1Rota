<?php

namespace App\Http\Requests\Auth;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Models\User;
use App\Rules\AcceptsMail;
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
        ];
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
        ];
    }
}
