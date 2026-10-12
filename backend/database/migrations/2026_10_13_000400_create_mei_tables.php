<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * MEI e impostos (M11). O limite anual do MEI vale por CNPJ (pessoa), por isso
 * os lançamentos são do tenant e não de um perfil de veículo. O limite legal é
 * informado pelo motorista (sem constante fiscal fixa no código).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.tenants', function (Blueprint $table) {
            $table->decimal('mei_annual_limit', 18, 2)->nullable();
        });

        Schema::create('finance.mei_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->date('competence');
            $table->decimal('gross_revenue', 18, 2);
            $table->decimal('das_amount', 18, 2)->default(0);
            $table->date('das_paid_at')->nullable();
            $table->decimal('platform_withholding', 18, 2)->default(0);
            $table->foreignUuid('updated_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
            $table->unique(['tenant_id', 'competence']);
        });

        DB::statement("ALTER TABLE finance.mei_records ADD CONSTRAINT mei_records_competence_check CHECK (competence = date_trunc('month', competence)::date)");
        DB::statement('ALTER TABLE finance.mei_records ADD CONSTRAINT mei_records_values_check CHECK (gross_revenue >= 0 AND das_amount >= 0 AND platform_withholding >= 0)');
        DB::statement('ALTER TABLE core.tenants ADD CONSTRAINT tenants_mei_limit_check CHECK (mei_annual_limit IS NULL OR mei_annual_limit > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('finance.mei_records');
        DB::statement('ALTER TABLE core.tenants DROP CONSTRAINT IF EXISTS tenants_mei_limit_check');
        Schema::table('core.tenants', function (Blueprint $table) {
            $table->dropColumn('mei_annual_limit');
        });
    }
};
