<?php

namespace App\Domain\Finance\Policies;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Finance\Models\Earning;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\AuthorizesWithinTenant;

final class EarningPolicy
{
    use AuthorizesWithinTenant;

    public function viewAny(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id);
    }

    public function create(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id)
            && $profile->isActive();
    }

    public function view(User $user, Earning $earning): bool
    {
        return $this->ownsTenantResource($user, $earning->tenant_id);
    }

    public function update(User $user, Earning $earning): bool
    {
        return $this->ownsTenantResource($user, $earning->tenant_id);
    }

    public function delete(User $user, Earning $earning): bool
    {
        return $this->ownsTenantResource($user, $earning->tenant_id);
    }
}
