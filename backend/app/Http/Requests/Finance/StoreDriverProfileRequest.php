<?php

namespace App\Http\Requests\Finance;

use App\Domain\Finance\Enums\ProfileType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreDriverProfileRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'profile_type' => ['required', Rule::enum(ProfileType::class)],
            'tenant_id' => ['prohibited'],
        ];
    }

    public function profileType(): ProfileType
    {
        return ProfileType::from($this->validated('profile_type'));
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['profile_type' => 'perfil do veículo'];
    }
}
