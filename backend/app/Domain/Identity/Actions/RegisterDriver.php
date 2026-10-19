<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Finance\Models\DriverProfile;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Enums\MembershipRole;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Support\Facades\DB;

/**
 * Cadastro do motorista (doc. mestre §7.1): cria, de forma atômica, a
 * identidade, o tenant próprio, o vínculo de titular e o primeiro perfil
 * operacional escolhido (carro próprio ou alugado).
 */
final class RegisterDriver
{
    public function __construct(private readonly TenantTransaction $tenantTransaction) {}

    public function handle(string $name, string $email, string $password, ProfileType $profileType, ?string $phone = null, bool $commercial = false): User
    {
        return DB::transaction(function () use ($name, $email, $password, $profileType, $phone, $commercial): User {
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
            ]);
            if ($commercial) {
                $user->forceFill(['status' => UserStatus::PendingActivation, 'commercial_registration' => true])->save();
            }
            if ($phone !== null) {
                $user->forceFill(['phone' => $phone])->save();
            }

            $tenant = Tenant::create(['display_name' => $name]);

            TenantMembership::create([
                'tenant_id' => $tenant->getKey(),
                'user_id' => $user->getKey(),
                'role' => MembershipRole::Owner,
            ]);

            // Ainda não há sessão autorizada nesta etapa; o tenant é explícito,
            // inclusive para o RLS do PostgreSQL.
            $this->tenantTransaction->run($tenant->getKey(), function () use ($tenant, $profileType): void {
                $profile = new DriverProfile(['profile_type' => $profileType]);
                $profile->tenant_id = $tenant->getKey();
                $profile->save();
            });

            return $user;
        });
    }
}
