<?php

namespace App\Console\Commands;

use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Manutenção do billing (agendada de hora em hora).
 *
 * Cancelamentos agendados que chegaram à data: com provedor real, o próprio
 * provedor envia o encerramento por webhook e nada é feito aqui (o acesso já
 * termina na data, ver SubscriptionAccess). Com o provedor SIMULADO, este
 * comando faz o papel do provedor e entrega o evento subscription_canceled
 * pelo caminho normal dos webhooks.
 */
final class MaintainBilling extends Command
{
    protected $signature = 'n1rota:billing:maintain';

    protected $description = 'Efetiva cancelamentos agendados de assinaturas simuladas cuja data chegou';

    public function handle(SimulatedProviderEvents $simulated, TenantTransaction $tenantTransaction): int
    {
        if (! $simulated->available()) {
            $this->info('Provedor simulado indisponível neste ambiente: cancelamentos são efetivados pelo provedor real.');

            return self::SUCCESS;
        }

        $due = DB::select(<<<'SQL'
            select id, tenant_id from admin.billing_subscriptions()
             where is_simulated and provider = 'simulated' and cancel_at is not null and cancel_at <= ?
               and status not in ('canceled', 'expired')
            SQL, [now()]);

        $applied = 0;
        foreach ($due as $row) {
            $subscription = $tenantTransaction->run($row->tenant_id, fn () => Subscription::withoutGlobalScope(TenantScope::class)
                ->with('plan')->whereKey($row->id)->first());

            if ($subscription !== null && $simulated->emit($subscription, ProviderEventType::SubscriptionCanceled, [
                'event_id' => 'sim_evt_cancel_'.$subscription->id,
            ]) === 'processed') {
                $applied++;
            }
        }

        $this->info("[SIMULAÇÃO] Cancelamentos efetivados: {$applied} de ".count($due).'.');

        return self::SUCCESS;
    }
}
