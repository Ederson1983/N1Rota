<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Forma de pagamento da assinatura (cartão recorrente ou Pix mensal manual),
 * usada pelos provedores reais (Asaas). Opcional: as assinaturas existentes
 * (simuladas) continuam sem valor, e nenhum dado é alterado.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table billing.subscriptions add column payment_method varchar(20) null');
        DB::statement("alter table billing.subscriptions add constraint subscriptions_payment_method_check
            check (payment_method is null or payment_method in ('credit_card', 'pix'))");
    }

    public function down(): void
    {
        // Não apaga em silêncio: com formas de pagamento gravadas, a reversão é recusada.
        if (DB::scalar('select count(*) from billing.subscriptions where payment_method is not null') > 0) {
            throw new RuntimeException('Há assinaturas com forma de pagamento; a reversão apagaria dados.');
        }

        DB::statement('alter table billing.subscriptions drop constraint subscriptions_payment_method_check');
        DB::statement('alter table billing.subscriptions drop column payment_method');
    }
};
