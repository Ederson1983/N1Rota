<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Custos operacionais (M05): combustível, lavagem, pedágio, estacionamento,
 * multa e outros, com litros apenas para combustível (campos do Rota Livre).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance.operating_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->date('expense_date');
            $table->string('category', 20);
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 18, 2);
            $table->decimal('fuel_liters', 12, 3)->nullable();
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'profile_id'])
                ->references(['tenant_id', 'id'])
                ->on('finance.driver_profiles')
                ->restrictOnDelete();

            // Listagem e somatórios mensais por perfil (e filtro por categoria).
            $table->index(['tenant_id', 'profile_id', 'expense_date']);
        });

        $checks = [
            'operating_expenses_category_check' => "category IN ('fuel', 'car_wash', 'toll', 'parking', 'fine', 'other')",
            'operating_expenses_amount_positive_check' => 'amount > 0',
            'operating_expenses_liters_check' => "fuel_liters IS NULL OR (category = 'fuel' AND fuel_liters > 0)",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("ALTER TABLE finance.operating_expenses ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('finance.operating_expenses');
    }
};
