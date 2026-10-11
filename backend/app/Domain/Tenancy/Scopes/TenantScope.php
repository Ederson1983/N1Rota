<?php

namespace App\Domain\Tenancy\Scopes;

use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Restringe toda consulta ao tenant autorizado. Sem contexto, a consulta
 * falha em vez de retornar dados de todos os tenants.
 */
final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $context = app(TenantContext::class);

        if (! $context->has()) {
            throw TenantContextUnavailable::forQuery($model::class);
        }

        $builder->where($model->qualifyColumn('tenant_id'), $context->tenantId());
    }
}
