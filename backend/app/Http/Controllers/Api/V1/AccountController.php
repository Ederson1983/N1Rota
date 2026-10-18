<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UpdateAccountRequest;
use App\Http\Resources\TenantContextResource;
use Illuminate\Support\Facades\DB;

/**
 * Dados do motorista (M13). O nome é da identidade (usuário) e também nomeia
 * o tenant; cidade, plataformas e fuso pertencem ao tenant.
 */
final class AccountController extends Controller
{
    public function update(UpdateAccountRequest $request, TenantContext $context): TenantContextResource
    {
        $tenant = $context->tenant();
        $this->authorize('update', $tenant);

        $attributes = $request->accountAttributes();

        DB::transaction(function () use ($request, $tenant, $attributes): void {
            $request->user()->forceFill([
                'name' => $attributes['name'],
                ...($request->hasPhone() ? ['phone' => $request->phone()] : []),
            ])->save();

            $tenant->fill([
                'display_name' => $attributes['name'],
                'city' => $attributes['city'],
                'platforms' => $attributes['platforms'],
                'timezone' => $attributes['timezone'],
            ])->save();
        });

        return new TenantContextResource($context, DriverProfile::query()->orderBy('profile_type')->get());
    }
}
