<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Vínculo autorizado entre um usuário e um tenant.
 *
 * Não usa o escopo de tenant: é justamente o registro consultado para
 * resolver o contexto antes de ele existir.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property MembershipRole $role
 * @property MembershipStatus $status
 */
class TenantMembership extends Model
{
    use HasUuids;

    protected $table = 'core.tenant_memberships';

    protected $fillable = ['tenant_id', 'user_id', 'role', 'status'];

    protected $attributes = [
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'role' => MembershipRole::class,
            'status' => MembershipStatus::class,
        ];
    }

    public function isActive(): bool
    {
        return $this->status === MembershipStatus::Active;
    }

    /** @return BelongsTo<Tenant, $this> */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
