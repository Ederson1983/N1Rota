<?php

namespace App\Domain\Tenancy;

use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;

/**
 * Tenant autorizado da operação corrente.
 *
 * Registrado como binding "scoped": o container o descarta ao fim de cada
 * requisição ou job, impedindo que workers herdem contexto residual.
 * O tenant nunca é aceito do navegador; ele é resolvido a partir do vínculo
 * (membership) do usuário autenticado.
 */
final class TenantContext
{
    private ?Tenant $tenant = null;

    private ?TenantMembership $membership = null;

    public function set(Tenant $tenant, TenantMembership $membership): void
    {
        $this->tenant = $tenant;
        $this->membership = $membership;
    }

    public function clear(): void
    {
        $this->tenant = null;
        $this->membership = null;
    }

    public function has(): bool
    {
        return $this->tenant !== null;
    }

    public function tenant(): Tenant
    {
        return $this->tenant ?? throw TenantContextUnavailable::notResolved();
    }

    public function tenantId(): string
    {
        return $this->tenant()->getKey();
    }

    public function membership(): TenantMembership
    {
        return $this->membership ?? throw TenantContextUnavailable::notResolved();
    }

    /**
     * Executa um callback sob outro tenant e restaura o contexto anterior.
     * Destinado a jobs, comandos e testes que precisam de contexto explícito.
     */
    public function runAs(Tenant $tenant, TenantMembership $membership, callable $callback): mixed
    {
        $previousTenant = $this->tenant;
        $previousMembership = $this->membership;

        $this->set($tenant, $membership);

        try {
            return $callback();
        } finally {
            $this->tenant = $previousTenant;
            $this->membership = $previousMembership;
        }
    }
}
