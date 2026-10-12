<?php

namespace Database\Factories\Concerns;

use App\Domain\Tenancy\Database\TenantTransaction;
use Illuminate\Support\Collection;

/**
 * Factories de registros de tenant gravam sob o tenant do próprio registro,
 * como a aplicação faz: a role de runtime está sujeita ao RLS.
 */
trait CreatesWithinTenant
{
    protected function store(Collection $results)
    {
        $tenantIds = $results->pluck('tenant_id')->filter()->unique();

        if ($tenantIds->count() !== 1) {
            parent::store($results);

            return;
        }

        app(TenantTransaction::class)->run((string) $tenantIds->first(), function () use ($results): void {
            parent::store($results);
        });
    }
}
