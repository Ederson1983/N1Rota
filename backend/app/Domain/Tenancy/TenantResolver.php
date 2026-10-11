<?php

namespace App\Domain\Tenancy;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Enums\MembershipStatus;
use App\Domain\Tenancy\Enums\TenantStatus;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolve o vínculo autorizado do usuário. O tenant preferido vem apenas da
 * sessão do servidor; qualquer valor é revalidado contra os vínculos ativos.
 */
final class TenantResolver
{
    public function resolveFor(User $user, ?string $preferredTenantId = null): ?TenantMembership
    {
        if (! $user->isActive()) {
            return null;
        }

        if ($preferredTenantId !== null) {
            $preferred = $this->activeMemberships($user)
                ->where('tenant_id', $preferredTenantId)
                ->first();

            if ($preferred !== null) {
                return $preferred;
            }
        }

        $memberships = $this->activeMemberships($user)->limit(2)->get();

        // Com mais de um vínculo, a escolha precisa ser explícita (fluxo futuro).
        return $memberships->count() === 1 ? $memberships->first() : null;
    }

    /** @return Builder<TenantMembership> */
    private function activeMemberships(User $user): Builder
    {
        return TenantMembership::query()
            ->with('tenant')
            ->where('user_id', $user->getKey())
            ->where('status', MembershipStatus::Active)
            ->whereHas('tenant', fn (Builder $tenant) => $tenant->where('status', TenantStatus::Active));
    }
}
