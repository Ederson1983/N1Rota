<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Evento agregado "sign_up" (cadastro gratuito) no funil, com a origem da
 * campanha (utm_source/medium/campaign). Sem vínculo com usuário ou conta:
 * serve só para contar cadastros por campanha.
 */
return new class extends Migration
{
    private const PREVIOUS = "'landing_view', 'lead', 'initiate_checkout', 'payment_pending', 'payment_declined', 'purchase', 'account_activated', 'subscription_renewed', 'duplicate_payment'";

    public function up(): void
    {
        DB::statement('alter table sales.funnel_events drop constraint funnel_events_name_check');
        DB::statement('alter table sales.funnel_events add constraint funnel_events_name_check check (event_name in ('.self::PREVIOUS.", 'sign_up'))");
    }

    public function down(): void
    {
        // Não apaga em silêncio: com contagens de cadastro gravadas, a reversão é recusada.
        if (DB::scalar("select count(*) from sales.funnel_events where event_name = 'sign_up'") > 0) {
            throw new RuntimeException('Há contagens de cadastro (sign_up); a reversão apagaria dados.');
        }

        DB::statement('alter table sales.funnel_events drop constraint funnel_events_name_check');
        DB::statement('alter table sales.funnel_events add constraint funnel_events_name_check check (event_name in ('.self::PREVIOUS.'))');
    }
};
