<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Perfis operacionais (owner/renter) e ganhos (M02, M13).
 *
 * A FK composta (tenant_id, profile_id) impede, no próprio banco, que um
 * ganho aponte para o perfil de outro tenant (doc. mestre §6.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance.driver_profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('core.tenants')->restrictOnDelete();
            $table->string('profile_type', 20);
            $table->string('status', 20)->default('active');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'profile_type']);
            // Alvo das FKs compostas das entidades financeiras.
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement("ALTER TABLE finance.driver_profiles ADD CONSTRAINT driver_profiles_type_check CHECK (profile_type IN ('owner', 'renter'))");
        DB::statement("ALTER TABLE finance.driver_profiles ADD CONSTRAINT driver_profiles_status_check CHECK (status IN ('active', 'archived'))");

        Schema::create('finance.earnings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('work_date');
            $table->string('platform', 20);
            $table->string('shift', 20);
            $table->decimal('amount', 18, 2);
            $table->string('amount_basis', 10);
            $table->decimal('tips', 18, 2)->default(0);
            $table->integer('rides_count')->default(0);
            $table->decimal('distance_km', 12, 3)->default(0);
            $table->integer('worked_minutes')->default(0);
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'profile_id'])
                ->references(['tenant_id', 'id'])
                ->on('finance.driver_profiles')
                ->restrictOnDelete();

            $table->index(['tenant_id', 'profile_id', 'work_date']);
        });

        $checks = [
            'earnings_platform_check' => "platform IN ('uber', 'ninety_nine', 'indrive', 'private')",
            'earnings_shift_check' => "shift IN ('morning', 'afternoon', 'night', 'dawn', 'full_day')",
            'earnings_amount_basis_check' => "amount_basis IN ('net', 'gross')",
            'earnings_amount_positive_check' => 'amount > 0',
            'earnings_tips_non_negative_check' => 'tips >= 0',
            'earnings_rides_non_negative_check' => 'rides_count >= 0',
            'earnings_distance_non_negative_check' => 'distance_km >= 0',
            'earnings_worked_minutes_range_check' => 'worked_minutes BETWEEN 0 AND 1440',
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("ALTER TABLE finance.earnings ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance.earnings');
        Schema::dropIfExists('finance.driver_profiles');
    }
};
