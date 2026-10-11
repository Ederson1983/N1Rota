<?php

namespace App\Domain\Tenancy\Concerns;

use App\Domain\Tenancy\Exceptions\CrossTenantViolation;
use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aplica o isolamento Multi-Tenant a um model financeiro:
 * - consultas sempre filtradas pelo tenant do contexto;
 * - tenant_id preenchido pelo contexto na criação (nunca pelo cliente);
 * - tenant_id imutável após a criação.
 *
 * @mixin Model
 */
trait BelongsToTenant
{
    public static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (Model $model): void {
            $context = app(TenantContext::class);

            if (! $context->has()) {
                if (blank($model->getAttribute('tenant_id'))) {
                    throw TenantContextUnavailable::forWrite($model::class);
                }

                // Sem contexto (seeders, importação legada, fábricas de teste):
                // o tenant precisa ser explícito e validado pelas FKs.
                return;
            }

            $tenantId = $model->getAttribute('tenant_id');

            if (blank($tenantId)) {
                $model->setAttribute('tenant_id', $context->tenantId());
            } elseif ($tenantId !== $context->tenantId()) {
                throw CrossTenantViolation::onCreate($model::class);
            }
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty('tenant_id')) {
                throw CrossTenantViolation::onTenantChange($model::class);
            }
        });
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
