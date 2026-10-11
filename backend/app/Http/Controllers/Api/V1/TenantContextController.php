<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Resources\TenantContextResource;

final class TenantContextController extends Controller
{
    public function __invoke(TenantContext $context): TenantContextResource
    {
        $this->authorize('viewAny', DriverProfile::class);

        return new TenantContextResource($context, DriverProfile::query()->orderBy('profile_type')->get());
    }
}
