<?php

namespace App\Http\Requests\Account;

use App\Domain\Finance\Enums\Platform;
use App\Domain\Tenancy\BrazilianTimezones;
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
            'tenant_id' => ['prohibited'],
        ];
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
        ];
    }
}
