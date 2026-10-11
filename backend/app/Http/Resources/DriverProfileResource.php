<?php

namespace App\Http\Resources;

use App\Domain\Finance\Models\DriverProfile;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin DriverProfile */
final class DriverProfileResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'profile_type' => $this->profile_type->value,
            'status' => $this->status->value,
        ];
    }
}
