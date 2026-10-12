<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parâmetros da Régua do Dia (M03) e metas (M04), por perfil e versionados
 * por competência: cada linha vale a partir de effective_from (1º dia do mês)
 * até a próxima. Alterar um mês não apaga os parâmetros históricos
 * (doc. mestre §10.4). Owner e renter nunca compartilham linhas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance.financial_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('effective_from');
            $table->decimal('desired_income', 18, 2);
            $table->boolean('include_personal_expenses')->default(true);
            // Estimativas mensais provisórias até os módulos M06/M07/M08/M10 (F2–F3).
            $table->decimal('personal_expenses_monthly', 18, 2)->default(0);
            $table->decimal('debt_installments_monthly', 18, 2)->default(0);
            $table->decimal('operating_costs_monthly', 18, 2)->default(0);
            $table->decimal('taxes_monthly', 18, 2)->default(0);
            $table->decimal('reserve_percentage', 9, 4)->default(0);
            $table->decimal('platform_rate', 9, 4)->default(0);
            $table->smallInteger('planned_workdays');
            $table->foreignUuid('updated_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $this->profileForeignKeys($table);
            $table->unique(['tenant_id', 'profile_id', 'effective_from']);
        });

        $this->checks('finance.financial_settings', [
            'financial_settings_effective_from_check' => "effective_from = date_trunc('month', effective_from)::date",
            'financial_settings_money_check' => 'desired_income >= 0 AND personal_expenses_monthly >= 0 AND debt_installments_monthly >= 0 AND operating_costs_monthly >= 0 AND taxes_monthly >= 0',
            'financial_settings_reserve_check' => 'reserve_percentage BETWEEN 0 AND 100',
            'financial_settings_platform_rate_check' => 'platform_rate >= 0 AND platform_rate < 100',
            'financial_settings_workdays_check' => 'planned_workdays BETWEEN 1 AND 31',
        ]);

        Schema::create('finance.financial_goals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('effective_from');
            // Metas do Rota Livre (bruto, líquido, semanal, diária, km, corridas, horas, economia).
            // NULL = meta não definida.
            $table->decimal('monthly_received', 18, 2)->nullable();
            $table->decimal('monthly_gross_revenue', 18, 2)->nullable();
            $table->decimal('monthly_operating_result', 18, 2)->nullable();
            $table->decimal('monthly_distance_km', 12, 3)->nullable();
            $table->integer('monthly_rides')->nullable();
            $table->integer('monthly_worked_minutes')->nullable();
            $table->decimal('monthly_savings', 18, 2)->nullable();
            $table->decimal('weekly_received', 18, 2)->nullable();
            $table->decimal('daily_received', 18, 2)->nullable();
            $table->foreignUuid('updated_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $this->profileForeignKeys($table);
            $table->unique(['tenant_id', 'profile_id', 'effective_from']);
        });

        $this->checks('finance.financial_goals', [
            'financial_goals_effective_from_check' => "effective_from = date_trunc('month', effective_from)::date",
            'financial_goals_positive_check' => 'COALESCE(monthly_received, 1) > 0 AND COALESCE(monthly_gross_revenue, 1) > 0'
                .' AND COALESCE(monthly_operating_result, 1) > 0 AND COALESCE(monthly_distance_km, 1) > 0'
                .' AND COALESCE(monthly_rides, 1) > 0 AND COALESCE(monthly_worked_minutes, 1) > 0'
                .' AND COALESCE(monthly_savings, 1) > 0 AND COALESCE(weekly_received, 1) > 0'
                .' AND COALESCE(daily_received, 1) > 0',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('finance.financial_goals');
        Schema::dropIfExists('finance.financial_settings');
    }

    private function profileForeignKeys(Blueprint $table): void
    {
        $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
        $table->foreign(['tenant_id', 'profile_id'])
            ->references(['tenant_id', 'id'])
            ->on('finance.driver_profiles')
            ->restrictOnDelete();
    }

    /** @param  array<string, string>  $checks */
    private function checks(string $table, array $checks): void
    {
        foreach ($checks as $name => $expression) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
