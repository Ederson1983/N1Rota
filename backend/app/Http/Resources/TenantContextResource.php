<?php

namespace App\Http\Resources;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * Contexto autorizado da sessão: tenant, papel e perfis operacionais.
 *
 * @property TenantContext $resource
 */
final class TenantContextResource extends JsonResource
{
    /** @param  Collection<int, DriverProfile>  $profiles */
    public function __construct(TenantContext $context, private readonly Collection $profiles)
    {
        parent::__construct($context);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $tenant = $this->resource->tenant();

        return [
            'tenant' => [
                'id' => $tenant->id,
                'display_name' => $tenant->display_name,
                'timezone' => $tenant->timezone,
                'city' => $tenant->city,
                'platforms' => $tenant->platforms,
                'today' => $tenant->today()->toDateString(),
            ],
            'membership' => [
                'role' => $this->resource->membership()->role->value,
            ],
            'profiles' => DriverProfileResource::collection($this->profiles),
        ];
    }
}
