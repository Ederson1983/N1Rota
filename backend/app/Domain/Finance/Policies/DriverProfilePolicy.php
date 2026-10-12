<?php

namespace App\Domain\Finance\Policies;

use App\Domain\Finance\Enums\ProfileType;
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

    /** Aluguel semanal (M08): exclusivo do perfil de carro alugado. */
    public function manageRental(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id) && $profile->profile_type === ProfileType::Renter;
    }

    /** Veículo e manutenção (M09/M10): exclusivos do perfil de carro próprio. */
    public function manageOwnedVehicle(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id) && $profile->profile_type === ProfileType::Owner;
    }

    /** Configurar parâmetros da Régua e metas do perfil. */
    public function configure(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id) && $profile->isActive();
    }
}
