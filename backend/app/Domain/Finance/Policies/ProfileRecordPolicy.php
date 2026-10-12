<?php

namespace App\Domain\Finance\Policies;

use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Concerns\AuthorizesWithinTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Regras comuns aos lançamentos de um perfil operacional (ganhos, custos):
 * o perfil e o registro pertencem ao tenant autorizado; novos lançamentos
 * exigem perfil ativo.
 */
abstract class ProfileRecordPolicy
{
    use AuthorizesWithinTenant;

    public function viewAny(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id);
    }

    public function create(User $user, DriverProfile $profile): bool
    {
        return $this->ownsTenantResource($user, $profile->tenant_id) && $profile->isActive();
    }

    public function view(User $user, Model $record): bool
    {
        return $this->ownsTenantResource($user, $record->getAttribute('tenant_id'));
    }

    public function update(User $user, Model $record): bool
    {
        return $this->ownsTenantResource($user, $record->getAttribute('tenant_id'));
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->ownsTenantResource($user, $record->getAttribute('tenant_id'));
    }
}
