<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Despesas pessoais (M06): despesas fixas/variáveis, recorrentes ou pontuais,
 * com vencimento mensal e pagamentos por competência (separa previsão de
 * pagamento — auditoria L06).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance.personal_expenses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('profile_id');
            $table->string('category', 30);
            $table->string('subcategory', 40);
            $table->string('description', 255)->nullable();
            $table->decimal('amount', 18, 2);
            $table->string('expense_type', 10);
            $table->boolean('is_recurring');
            $table->smallInteger('due_day');
            // Competências (1º dia do mês). Pontual: start = end.
            $table->date('start_month');
            $table->date('end_month')->nullable();
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('updated_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
            $table->foreign(['tenant_id', 'profile_id'])->references(['tenant_id', 'id'])->on('finance.driver_profiles')->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'profile_id', 'start_month']);
        });

        $this->checks('finance.personal_expenses', [
            'personal_expenses_category_check' => "category IN ('housing', 'utilities', 'food', 'health', 'education', 'leisure', 'personal_transport', 'other')",
            'personal_expenses_type_check' => "expense_type IN ('fixed', 'variable')",
            'personal_expenses_amount_check' => 'amount > 0',
            'personal_expenses_due_day_check' => 'due_day BETWEEN 1 AND 31',
            'personal_expenses_months_check' => "start_month = date_trunc('month', start_month)::date AND (end_month IS NULL OR (end_month = date_trunc('month', end_month)::date AND end_month >= start_month))",
            'personal_expenses_one_off_check' => 'is_recurring OR end_month = start_month',
        ]);

        Schema::create('finance.personal_expense_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('expense_id');
            $table->date('competence');
            $table->decimal('amount_paid', 18, 2);
            $table->date('paid_at');
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'expense_id'])->references(['tenant_id', 'id'])->on('finance.personal_expenses')->cascadeOnDelete();
            $table->unique(['expense_id', 'competence']);
        });

        $this->checks('finance.personal_expense_payments', [
            'personal_expense_payments_amount_check' => 'amount_paid > 0',
            'personal_expense_payments_competence_check' => "competence = date_trunc('month', competence)::date",
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('finance.personal_expense_payments');
        Schema::dropIfExists('finance.personal_expenses');
    }

    /** @param  array<string, string>  $checks */
    private function checks(string $table, array $checks): void
    {
        foreach ($checks as $name => $expression) {
            DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }
};
