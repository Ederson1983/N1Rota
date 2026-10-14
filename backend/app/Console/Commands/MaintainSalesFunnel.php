<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Manutenção do funil comercial (agendada de hora em hora):
 *
 * - Sessões de checkout vencidas sem pagamento → expired; a intenção cuja
 *   última sessão venceu passa a "abandoned" (checkout abandonado).
 * - Intenções sem pagamento após o prazo → expired.
 * - Retenção: atribuição (UTMs e identificadores de clique) das intenções
 *   mais antigas que o prazo configurado é apagada; interessados sem
 *   nenhuma intenção restante são excluídos.
 */
final class MaintainSalesFunnel extends Command
{
    protected $signature = 'n1rota:sales:maintain';

    protected $description = 'Expira checkouts e intenções sem pagamento e aplica a retenção da atribuição';

    public function handle(): int
    {
        $sessions = DB::update("update sales.checkout_sessions set status = 'expired', updated_at = now() where status = 'open' and expires_at <= now()");

        $abandoned = DB::update(<<<'SQL'
            update sales.checkout_intents i set status = 'abandoned', updated_at = now()
             where i.status = 'checkout_open'
               and not exists (select 1 from sales.checkout_sessions s where s.intent_id = i.id and s.status in ('open', 'pending', 'paid'))
            SQL);

        $expired = DB::update("update sales.checkout_intents set status = 'expired', updated_at = now() where status in ('identified', 'checkout_open', 'payment_declined', 'abandoned') and expires_at <= now()");

        $days = (int) config('n1rota.sales.attribution_retention_days');
        $pruned = DB::update(
            "update sales.checkout_intents set attribution = '{}'::jsonb, updated_at = now() where attribution <> '{}'::jsonb and created_at < now() - make_interval(days => ?)",
            [$days],
        );
        $leads = DB::delete(
            'delete from sales.leads l where l.created_at < now() - make_interval(days => ?) and not exists (select 1 from sales.checkout_intents i where i.lead_id = l.id and i.status in (\'paid\', \'activated\', \'requires_review\'))',
            [$days],
        );

        $this->info("Sessões vencidas: {$sessions}; abandonadas: {$abandoned}; intenções expiradas: {$expired}; atribuições apagadas: {$pruned}; interessados removidos: {$leads}.");

        return self::SUCCESS;
    }
}
