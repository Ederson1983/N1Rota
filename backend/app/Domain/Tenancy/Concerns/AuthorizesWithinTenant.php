<?php

namespace App\Domain\Tenancy\Concerns;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\TenantContext;

/**
 * Regra base das policies tenant-bound: o usuário precisa ser o titular do
 * vínculo ativo que resolveu o contexto, e o recurso precisa pertencer a
 * esse mesmo tenant (defesa contra IDOR/BOLA, doc. mestre §7.2).
 */
trait AuthorizesWithinTenant
{
    protected function actsWithinCurrentTenant(User $user): bool
    {
        $context = app(TenantContext::class);

        if (! $context->has() || ! $user->isActive()) {
            return false;
        }

        $membership = $context->membership();

        return $membership->isActive()
            && $membership->user_id === $user->getKey()
            && $membership->tenant_id === $context->tenantId();
    }

    protected function ownsTenantResource(User $user, string $resourceTenantId): bool
    {
        return $this->actsWithinCurrentTenant($user)
            && $resourceTenantId === app(TenantContext::class)->tenantId();
    }
}
