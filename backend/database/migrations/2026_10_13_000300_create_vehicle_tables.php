<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Domínio Vehicles (schema vehicle, doc. mestre §6.2):
 * - M08 aluguel semanal (perfil renter): parâmetros por competência + pagamentos;
 * - M09 manutenção e M10 veículo/depreciação (perfil owner).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS vehicle');

        Schema::create('vehicle.rental_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('effective_from');
            $table->decimal('weekly_amount', 18, 2);
            $table->smallInteger('workdays_per_week');
            $table->decimal('daily_fuel_estimate', 18, 2)->default(0);
            $table->decimal('other_monthly_costs', 18, 2)->default(0);
            $table->foreignUuid('updated_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $this->profileKeys($table);
            $table->unique(['tenant_id', 'profile_id', 'effective_from']);
        });

        $this->checks('vehicle.rental_settings', [
            'rental_settings_month_check' => "effective_from = date_trunc('month', effective_from)::date",
            'rental_settings_values_check' => 'weekly_amount > 0 AND daily_fuel_estimate >= 0 AND other_monthly_costs >= 0',
            'rental_settings_workdays_check' => 'workdays_per_week BETWEEN 1 AND 7',
        ]);

        Schema::create('vehicle.rental_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('amount', 18, 2);
            $table->smallInteger('workdays');
            $table->date('paid_at');
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $this->profileKeys($table);
            $table->index(['tenant_id', 'profile_id', 'period_start']);
        });

        $this->checks('vehicle.rental_payments', [
            'rental_payments_amount_check' => 'amount > 0',
            'rental_payments_workdays_check' => 'workdays BETWEEN 1 AND 7',
            'rental_payments_period_check' => 'period_end >= period_start AND period_end - period_start <= 6',
        ]);

        Schema::create('vehicle.vehicles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->string('display_name', 80);
            $table->smallInteger('model_year')->nullable();
            $table->decimal('acquisition_value', 18, 2);
            $table->decimal('residual_value', 18, 2);
            // Vida útil para a depreciação; 100.000 km é a premissa do Rota Livre (§10.3).
            $table->integer('depreciation_km');
            $table->decimal('current_odometer_km', 12, 1)->default(0);
            $table->decimal('monthly_km', 12, 1)->default(0);
            $table->decimal('ipva_monthly', 18, 2)->default(0);
            $table->decimal('insurance_monthly', 18, 2)->default(0);
            $table->decimal('financing_monthly', 18, 2)->default(0);
            $table->decimal('fuel_monthly', 18, 2)->default(0);
            $table->foreignUuid('updated_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $this->profileKeys($table);
            // Um veículo atual por perfil de carro próprio (histórico de trocas: incremento futuro).
            $table->unique(['tenant_id', 'profile_id']);
        });

        $this->checks('vehicle.vehicles', [
            'vehicles_values_check' => 'acquisition_value > 0 AND residual_value >= 0 AND residual_value <= acquisition_value',
            'vehicles_depreciation_km_check' => 'depreciation_km > 0',
            'vehicles_costs_check' => 'current_odometer_km >= 0 AND monthly_km >= 0 AND ipva_monthly >= 0 AND insurance_monthly >= 0 AND financing_monthly >= 0 AND fuel_monthly >= 0',
        ]);

        Schema::create('vehicle.maintenance_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('service_date');
            $table->string('service_type', 30);
            $table->string('description', 255)->nullable();
            $table->decimal('odometer_km', 12, 1)->nullable();
            $table->decimal('cost', 18, 2);
            $table->decimal('next_service_km', 12, 1)->nullable();
            $table->string('workshop', 120)->nullable();
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $this->profileKeys($table);
            $table->index(['tenant_id', 'profile_id', 'service_date']);
        });

        $this->checks('vehicle.maintenance_records', [
            'maintenance_type_check' => "service_type IN ('general_review', 'oil_change', 'tires', 'brakes', 'suspension', 'electrical', 'bodywork', 'other')",
            'maintenance_cost_check' => 'cost > 0',
            'maintenance_km_check' => 'odometer_km IS NULL OR odometer_km >= 0',
            'maintenance_next_km_check' => 'next_service_km IS NULL OR odometer_km IS NULL OR next_service_km > odometer_km',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('vehicle.maintenance_records');
        Schema::dropIfExists('vehicle.vehicles');
        Schema::dropIfExists('vehicle.rental_payments');
        Schema::dropIfExists('vehicle.rental_settings');
        DB::statement('DROP SCHEMA IF EXISTS vehicle RESTRICT');
    }

    private function profileKeys(Blueprint $table): void
    {
        $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
        $table->foreign(['tenant_id', 'profile_id'])->references(['tenant_id', 'id'])->on('finance.driver_profiles')->restrictOnDelete();
    }

    /** @param  array<string, string>  $checks */
    private function checks(string $table, array $checks): void
    {
        foreach ($checks as $name => $expression) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
