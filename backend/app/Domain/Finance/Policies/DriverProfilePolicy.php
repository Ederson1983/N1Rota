<?php

namespace App\Domain\Finance\Policies;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\AuthorizesWithinTenant;

final class DriverProfilePolicy
{
    use AuthorizesWithinTenant;

    public function viewAny(User $user): bool
    {
        return $this->actsWithinCurrentTenant($user);
    }

    public function view(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id);
    }

    public function create(User $user): bool
    {
        return $this->actsWithinCurrentTenant($user);
    }

    /** Configurar parâmetros da Régua e metas do perfil. */
    public function configure(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id) && $profile->isActive();
    }
}
