<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cobrança excluída no provedor (ex.: Asaas PAYMENT_DELETED, renovação removida
 * por cancelamento): fica registrada como "canceled", sem nunca ter sido paga.
 * Aditiva: só amplia a lista de estados aceitos.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table billing.payment_transactions drop constraint payment_transactions_status_check');
        DB::statement("alter table billing.payment_transactions add constraint payment_transactions_status_check check (status in ('pending', 'succeeded', 'failed', 'refunded', 'canceled'))");
    }

    public function down(): void
    {
        if (DB::scalar("select count(*) from billing.payment_transactions where status = 'canceled'") > 0) {
            throw new RuntimeException('Há cobranças canceladas registradas: rollback recusado para não perder dados.');
        }

        DB::statement('alter table billing.payment_transactions drop constraint payment_transactions_status_check');
        DB::statement("alter table billing.payment_transactions add constraint payment_transactions_status_check check (status in ('pending', 'succeeded', 'failed', 'refunded'))");
    }
};
