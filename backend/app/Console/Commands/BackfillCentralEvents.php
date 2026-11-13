<?php

namespace App\Console\Commands;

use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Central\BillingEventsObserver;
use App\Domain\Central\CentralOutbox;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga inicial AUTORIZADA para a Central: um snapshot por assinatura e por cobrança existentes, com
 * os mesmos identificadores e backfill = true (a Central não dispara avisos históricos). Pagamentos
 * já confirmados entram como fatos com a referência do provedor. Executar uma vez por integração;
 * repetir gera novas versões dos mesmos registros (a Central não regride nem duplica fatos).
 */
final class BackfillCentralEvents extends Command
{
    protected $signature = 'n1rota:central:backfill {--confirm : Confirma a carga inicial autorizada}';

    protected $description = 'Enfileira a carga inicial de assinaturas e cobranças para a Nissitech Central.';

    public function handle(CentralOutbox $outbox, TenantTransaction $transactions): int
    {
        if (! $this->option('confirm')) {
            $this->warn('Carga inicial não executada: confirme com --confirm (autorização da operação).');

            return self::FAILURE;
        }
        $tenants = DB::table('core.tenants')->pluck('id');
        $counts = ['subscriptions' => 0, 'charges' => 0, 'payments' => 0];
        foreach ($tenants as $tenantId) {
            $transactions->run((string) $tenantId, function () use ($outbox, &$counts) {
                foreach (Subscription::withoutGlobalScope(TenantScope::class)->orderBy('created_at')->get() as $s) {
                    $outbox->record('subscription.updated', 'subscription', (string) $s->getKey(), BillingEventsObserver::subscriptionPayload($s), null, true);
                    $counts['subscriptions']++;
                }
                foreach (PaymentTransaction::withoutGlobalScope(TenantScope::class)->orderBy('occurred_at')->get() as $t) {
                    $outbox->record('charge.updated', 'charge', (string) $t->getKey(), BillingEventsObserver::chargePayload($t), $t->occurred_at, true);
                    $counts['charges']++;
                    if ($t->status->value === 'succeeded' || $t->status->value === 'refunded') {
                        $outbox->record('payment.confirmed', 'payment', (string) $t->getKey(), [
                            'payment_id' => (string) $t->getKey(), 'charge_id' => (string) $t->getKey(), 'gross' => (string) $t->amount,
                            'paid_on' => $t->occurred_at->setTimezone('America/Sao_Paulo')->toDateString(), 'provider' => ['key' => $t->provider, 'account' => null, 'payment_id' => $t->provider_reference],
                        ], $t->occurred_at, true);
                        $counts['payments']++;
                    }
                }
            });
        }
        $this->line(sprintf('Carga inicial enfileirada: %d assinatura(s), %d cobrança(s), %d pagamento(s).', $counts['subscriptions'], $counts['charges'], $counts['payments']));

        return self::SUCCESS;
    }
}
