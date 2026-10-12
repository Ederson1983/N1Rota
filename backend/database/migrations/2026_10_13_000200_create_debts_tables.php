<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dívidas e parcelas (M07). Cada parcela tem vencimento e pagamento próprios
 * (o Rota Livre só contava "pagas", sem data nem valor — auditoria L07).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance.debts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->string('description', 120);
            $table->string('creditor', 120)->nullable();
            $table->decimal('total_amount', 18, 2);
            $table->decimal('installment_amount', 18, 2);
            $table->smallInteger('installments_count');
            $table->date('first_due_date');
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'profile_id'])->references(['tenant_id', 'id'])->on('finance.driver_profiles')->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'profile_id']);
        });

        DB::statement('ALTER TABLE finance.debts ADD CONSTRAINT debts_amounts_check CHECK (total_amount > 0 AND installment_amount > 0)');
        DB::statement('ALTER TABLE finance.debts ADD CONSTRAINT debts_installments_check CHECK (installments_count BETWEEN 1 AND 480)');

        Schema::create('finance.debt_installments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->uuid('debt_id');
            $table->smallInteger('installment_number');
            $table->date('due_date');
            $table->decimal('amount', 18, 2);
            $table->decimal('paid_amount', 18, 2)->nullable();
            $table->date('paid_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'debt_id'])->references(['tenant_id', 'id'])->on('finance.debts')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'profile_id'])->references(['tenant_id', 'id'])->on('finance.driver_profiles')->restrictOnDelete();
            $table->unique(['debt_id', 'installment_number']);
            // Parcelas do mês por perfil (Régua, Dashboard, Relatórios).
            $table->index(['tenant_id', 'profile_id', 'due_date']);
        });

        DB::statement('ALTER TABLE finance.debt_installments ADD CONSTRAINT debt_installments_amount_check CHECK (amount > 0)');
        DB::statement('ALTER TABLE finance.debt_installments ADD CONSTRAINT debt_installments_payment_check CHECK ((paid_at IS NULL AND paid_amount IS NULL) OR (paid_at IS NOT NULL AND paid_amount > 0))');
    }

    public function down(): void
    {
        Schema::dropIfExists('finance.debt_installments');
        Schema::dropIfExists('finance.debts');
    }
};
