<?php

namespace App\Domain\Tenancy\Policies;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\AuthorizesWithinTenant;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;

final class TenantPolicy
{
    use AuthorizesWithinTenant;

    public function view(User $user, Tenant $tenant): bool
    {
        return $this->ownsTenantResource($user, $tenant->id);
    }

    /** Dados do motorista e fuso operacional: apenas o titular do tenant. */
    public function update(User $user, Tenant $tenant): bool
    {
        return $this->ownsTenantResource($user, $tenant->id)
            && app(TenantContext::class)->membership()->role === MembershipRole::Owner;
    }
}
