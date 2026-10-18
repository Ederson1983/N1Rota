<?php

namespace App\Http\Requests\Account;

use App\Domain\Finance\Enums\Platform;
use App\Domain\Identity\BrazilianPhone;
use App\Domain\Tenancy\BrazilianTimezones;
use App\Rules\BrazilianPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Dados do motorista (M13): nome, cidade, plataformas e fuso operacional. */
final class UpdateAccountRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'name' => trim((string) $this->input('name')),
            'city' => trim((string) $this->input('city')),
            ...($this->has('phone') ? ['phone' => is_string($this->input('phone')) ? trim($this->input('phone')) : $this->input('phone')] : []),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'platforms' => ['present', 'array', 'max:'.count(Platform::cases())],
            'platforms.*' => ['distinct', Rule::enum(Platform::class)],
            'timezone' => ['required', Rule::in(BrazilianTimezones::ALL)],
            // Opcional; ausente no envio (clientes antigos) = mantém o atual; vazio = remove.
            'phone' => ['sometimes', 'nullable', 'string', 'max:30', new BrazilianPhoneNumber],
            'tenant_id' => ['prohibited'],
        ];
    }

    /** O telefone veio no envio? (ausente = mantém o atual) */
    public function hasPhone(): bool
    {
        return array_key_exists('phone', $this->validated());
    }

    /** Telefone em E.164 (+55...) ou null para remover. */
    public function phone(): ?string
    {
        $phone = $this->validated('phone');

        return is_string($phone) && $phone !== '' ? BrazilianPhone::normalize($phone) : null;
    }

    /** @return array{name: string, city: string|null, platforms: list<string>, timezone: string} */
    public function accountAttributes(): array
    {
        $data = $this->validated();

        return [
            'name' => $data['name'],
            'city' => ($data['city'] ?? '') === '' ? null : $data['city'],
            'platforms' => array_values($data['platforms']),
            'timezone' => $data['timezone'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'city' => 'cidade',
            'platforms' => 'plataformas',
            'platforms.*' => 'plataforma',
            'timezone' => 'fuso horário',
            'phone' => 'telefone/WhatsApp',
        ];
    }
}
