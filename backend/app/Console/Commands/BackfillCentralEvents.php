<?php

namespace App\Console\Commands;

use App\Domain\Billing\Models\PaymentTransaction;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Central\BillingEventsObserver;
use App\Domain\Central\CentralOutbox;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga inicial AUTORIZADA para a Central, com os mesmos identificadores e backfill = true (a Central
 * não dispara avisos históricos): snapshot de assinatura, snapshot de cobrança, pagamento confirmado
 * (succeeded ou refunded) e, para cobrança reembolsada, o fato de reembolso ligado ao original — os
 * mesmos corpos dos eventos ao vivo (BillingEventsObserver).
 *
 * Recorte: --payment (uma ou mais transações; leva também a assinatura delas), --subscription
 * (assinaturas e suas transações), --since/--until (data do fato da transação). Sem recorte, tudo.
 * --dry-run conta o que seria enfileirado (volume, período, titulares, pagamentos já entregues) sem
 * gravar nada e sem exigir --confirm. Repetir gera novas versões dos mesmos registros: a Central não
 * regride snapshots e deduplica fatos pela identidade financeira.
 */
final class BackfillCentralEvents extends Command
{
    protected $signature = 'n1rota:central:backfill
        {--confirm : Confirma a carga autorizada}
        {--dry-run : Só conta o que seria enfileirado}
        {--payment=* : Id(s) da transação de pagamento (piloto unitário)}
        {--subscription=* : Id(s) da assinatura}
        {--since= : Transações com data do fato a partir de (AAAA-MM-DD)}
        {--until= : Transações com data do fato até (AAAA-MM-DD)}';

    protected $description = 'Enfileira a carga inicial (assinaturas, cobranças, pagamentos e reembolsos) para a Nissitech Central.';

    public function handle(CentralOutbox $outbox, TenantTransaction $transactions): int
    {
        $dry = (bool) $this->option('dry-run');
        if (! $dry && ! $this->option('confirm')) {
            $this->warn('Carga inicial não executada: confirme com --confirm (autorização da operação) ou use --dry-run.');

            return self::FAILURE;
        }
        // Filtro informado vazio (ex.: --payment= com variável não preenchida) NUNCA vira carga geral:
        // recusa antes de varrer titulares ou gravar na outbox. Carga geral = nenhum filtro informado.
        $payments = (array) $this->option('payment');
        $subscriptions = (array) $this->option('subscription');
        foreach (['payment' => $payments, 'subscription' => $subscriptions] as $name => $values) {
            foreach ($values as $value) {
                if (! is_string($value) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim($value)) !== 1) {
                    $this->error("--{$name} recebeu um valor vazio ou inválido: informe o id (UUID) de cada registro. Nada foi enfileirado.");

                    return self::FAILURE;
                }
            }
        }
        $payments = array_values(array_map('trim', $payments));
        $subscriptions = array_values(array_map('trim', $subscriptions));
        foreach (['since', 'until'] as $name) {
            if ($this->option($name) !== null && trim((string) $this->option($name)) === '') {
                $this->error("--{$name} foi informado vazio. Nada foi enfileirado.");

                return self::FAILURE;
            }
        }
        $since = $this->day((string) $this->option('since'), false);
        $until = $this->day((string) $this->option('until'), true);
        if ($since === false || $until === false) {
            $this->error('Use datas no formato AAAA-MM-DD.');

            return self::FAILURE;
        }
        $scoped = $payments !== [] || $subscriptions !== [] || $since !== null || $until !== null;

        $counts = ['tenants' => 0, 'subscriptions' => 0, 'charges' => 0, 'payments' => 0, 'refunds' => 0, 'payments_already_delivered' => 0, 'first_fact' => null, 'last_fact' => null];
        $selected = [];
        foreach (DB::table('core.tenants')->orderBy('id')->pluck('id') as $tenantId) {
            $transactions->run((string) $tenantId, function () use ($outbox, $dry, $payments, $subscriptions, $since, $until, $scoped, &$counts, &$selected) {
                $txs = PaymentTransaction::withoutGlobalScope(TenantScope::class)->orderBy('occurred_at')->orderBy('id')
                    ->when($payments !== [], fn ($q) => $q->whereIn('id', $payments))
                    ->when($subscriptions !== [], fn ($q) => $q->whereIn('subscription_id', $subscriptions))
                    ->when($since !== null, fn ($q) => $q->where('occurred_at', '>=', $since))
                    ->when($until !== null, fn ($q) => $q->where('occurred_at', '<=', $until))
                    ->get();
                // Assinaturas: as das transações do recorte (e as pedidas); sem recorte, todas.
                $subIds = $scoped ? array_values(array_unique(array_merge($subscriptions, $txs->pluck('subscription_id')->map(fn ($v) => (string) $v)->all()))) : null;
                $subs = Subscription::withoutGlobalScope(TenantScope::class)->orderBy('created_at')->when($subIds !== null, fn ($q) => $q->whereIn('id', $subIds))->get();
                if ($subs->isEmpty() && $txs->isEmpty()) {
                    return;
                }
                $counts['tenants']++;
                foreach ($subs as $s) {
                    $counts['subscriptions']++;
                    $dry || $outbox->record('subscription.updated', 'subscription', (string) $s->getKey(), BillingEventsObserver::subscriptionPayload($s), null, true);
                }
                foreach ($txs as $t) {
                    $counts['charges']++;
                    $dry || $outbox->record('charge.updated', 'charge', (string) $t->getKey(), BillingEventsObserver::chargePayload($t), $t->occurred_at, true);
                    $status = $t->status->value;
                    if ($status === 'succeeded' || $status === 'refunded') {
                        $counts['payments']++;
                        $counts['first_fact'] ??= $t->occurred_at->toIso8601ZuluString();
                        $counts['last_fact'] = $t->occurred_at->toIso8601ZuluString();
                        if (DB::table('integration.central_outbox')->where('event_type', 'payment.confirmed')->where('aggregate_id', (string) $t->getKey())->where('status', 'delivered')->exists()) {
                            $counts['payments_already_delivered']++;
                        }
                        $dry || $outbox->record('payment.confirmed', 'payment', (string) $t->getKey(), BillingEventsObserver::paymentPayload($t), $t->occurred_at, true);
                        $selected[] = '…'.substr((string) $t->getKey(), -4);
                    }
                    if ($status === 'refunded') {
                        $counts['refunds']++;
                        $dry || $outbox->record('payment.refunded', 'payment', (string) $t->getKey(), BillingEventsObserver::refundPayload($t), $t->occurred_at, true);
                    }
                }
            });
        }
        $this->line(sprintf('%s: %d titular(es), %d assinatura(s), %d cobrança(s), %d pagamento(s), %d reembolso(s); %d pagamento(s) já entregue(s) antes.',
            $dry ? 'Simulação (nada gravado)' : 'Carga enfileirada', $counts['tenants'], $counts['subscriptions'], $counts['charges'], $counts['payments'], $counts['refunds'], $counts['payments_already_delivered']));
        if ($counts['first_fact'] !== null) {
            $this->line("Período dos pagamentos: {$counts['first_fact']} a {$counts['last_fact']}.");
        }
        if ($scoped && $selected !== []) {
            $this->line('Pagamentos do recorte (mascarados): '.implode(', ', array_slice($selected, 0, 20)).(count($selected) > 20 ? ' …' : ''));
        }
        if ($scoped && $counts['payments'] === 0 && $counts['subscriptions'] === 0) {
            $this->warn('Nenhum registro no recorte informado.');
        }

        return self::SUCCESS;
    }

    private function day(string $value, bool $endOfDay): CarbonImmutable|false|null
    {
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return false;
        }
        $day = CarbonImmutable::parse($value, 'America/Sao_Paulo');

        return ($endOfDay ? $day->endOfDay() : $day->startOfDay())->utc();
    }
}
