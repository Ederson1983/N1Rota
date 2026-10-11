<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Identity e Tenancy (doc. mestre §5 e §6.3).
 * User = identidade; Tenant = unidade de dados e assinatura;
 * TenantMembership = vínculo autorizado entre ambos.
 *
 * Os valores dos CHECKs são um retrato histórico desta migration; novos
 * valores exigem nova migration.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('email', 254)->unique();
            $table->string('status', 20)->default('active');
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE core.users ADD CONSTRAINT users_status_check CHECK (status IN ('active', 'suspended'))");
        DB::statement('ALTER TABLE core.users ADD CONSTRAINT users_email_lowercase_check CHECK (email = lower(email))');

        Schema::create('core.tenants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('display_name', 120);
            $table->string('status', 20)->default('active');
            $table->string('timezone', 64)->default('America/Sao_Paulo');
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE core.tenants ADD CONSTRAINT tenants_status_check CHECK (status IN ('active', 'suspended', 'closed'))");

        Schema::create('core.tenant_memberships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('core.tenants')->restrictOnDelete();
            $table->foreignUuid('user_id')->constrained('core.users')->restrictOnDelete();
            $table->string('role', 20);
            $table->string('status', 20)->default('active');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'user_id']);
            $table->index('user_id');
        });

        DB::statement("ALTER TABLE core.tenant_memberships ADD CONSTRAINT tenant_memberships_role_check CHECK (role IN ('owner'))");
        DB::statement("ALTER TABLE core.tenant_memberships ADD CONSTRAINT tenant_memberships_status_check CHECK (status IN ('active', 'revoked'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.tenant_memberships');
        Schema::dropIfExists('core.tenants');
        Schema::dropIfExists('core.users');
    }
};
