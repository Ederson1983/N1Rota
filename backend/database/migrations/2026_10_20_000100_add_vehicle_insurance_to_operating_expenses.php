<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Seguro do veículo como categoria de custo operacional (M05).
 *
 * Cada registro é um PAGAMENTO efetivo (entra uma vez no mês da data). A
 * periodicidade e a parcela servem só para calcular o custo mensal
 * equivalente de referência; nada gera lançamentos adicionais. Registros
 * antigos em "Outros" não são migrados (não dá para presumir que sejam seguro).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE finance.operating_expenses
            ADD COLUMN insurance_period varchar(10) NULL,
            ADD COLUMN installment_number smallint NULL,
            ADD COLUMN installments_count smallint NULL');

        DB::statement('ALTER TABLE finance.operating_expenses DROP CONSTRAINT operating_expenses_category_check');

        $checks = [
            'operating_expenses_category_check' => "category IN ('fuel', 'car_wash', 'toll', 'parking', 'fine', 'vehicle_insurance', 'other')",
            // Periodicidade só no seguro, e obrigatória nele.
            'operating_expenses_insurance_period_check' => "(category = 'vehicle_insurance' AND insurance_period IN ('monthly', 'annual'))
                OR (category <> 'vehicle_insurance' AND insurance_period IS NULL)",
            // Parcela X de N: só no seguro anual, os dois campos juntos, 1 ≤ X ≤ N ≤ 12.
            'operating_expenses_installments_check' => "(installment_number IS NULL AND installments_count IS NULL)
                OR (insurance_period = 'annual' AND installments_count BETWEEN 2 AND 12
                    AND installment_number BETWEEN 1 AND installments_count)",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("ALTER TABLE finance.operating_expenses ADD CONSTRAINT {$name} CHECK ({$expression})");
        }
    }

    public function down(): void
    {
        // Só reverte se não houver registros de seguro (nunca apaga dados de usuários).
        $count = DB::scalar("SELECT count(*) FROM finance.operating_expenses WHERE category = 'vehicle_insurance'");
        if ($count > 0) {
            throw new RuntimeException('Há registros de Seguro do veículo; a reversão apagaria dados.');
        }

        DB::statement('ALTER TABLE finance.operating_expenses
            DROP CONSTRAINT operating_expenses_installments_check,
            DROP CONSTRAINT operating_expenses_insurance_period_check,
            DROP CONSTRAINT operating_expenses_category_check');
        DB::statement("ALTER TABLE finance.operating_expenses
            ADD CONSTRAINT operating_expenses_category_check CHECK (category IN ('fuel', 'car_wash', 'toll', 'parking', 'fine', 'other'))");
        DB::statement('ALTER TABLE finance.operating_expenses
            DROP COLUMN installments_count,
            DROP COLUMN installment_number,
            DROP COLUMN insurance_period');
    }
};
