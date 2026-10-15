<?php

namespace App\Domain\Admin\Queries;

use App\Domain\Admin\Metrics\SaasMetrics;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Indicadores comerciais do painel (visão geral e financeiro SaaS).
 *
 * Lê o billing só pelas funções SECURITY DEFINER do schema admin e o funil
 * comercial (sales.*); nunca toca lançamentos financeiros dos motoristas.
 * Dados do provedor simulado e reais nunca se misturam: cada consulta é de
 * um dos dois universos.
 *
 * @phpstan-type Filters array{from: CarbonImmutable, to: CarbonImmutable, simulated: bool, plan?: string|null, origin?: string|null}
 */
final class CommercialReports
{
    public const PER_PAGE = 20;

    /**
     * @param  Filters  $filters
     * @return array<string, mixed>
     */
    public function overview(array $filters, CarbonImmutable $now): array
    {
        $events = $this->events($filters);
        $metrics = new SaasMetrics($events);
        $period = $metrics->period($filters['from'], $filters['to']);
        $subscriptions = $this->subscriptionRows($filters);
        $payments = $this->paymentTotals($filters);

        return [
            'customers' => [
                'accounts' => $this->accountCount(),
                'subscribers_by_status' => $this->countBy($subscriptions, 'status'),
                'new_subscribers' => $period['customers']['new'],
                'reactivated' => $period['customers']['reactivation'],
                'paying_at_start' => $period['customers']['paying_at_start'],
                'paying_at_end' => $period['customers']['paying_at_end'],
                'cancellations_requested' => $this->cancellationRequests($filters),
                'cancellations_effective' => $this->effectiveCancellations($filters),
            ],
            'mrr' => [
                'current' => $metrics->mrrAt($now),
                'start' => $period['mrr_start'],
                'end' => $period['mrr_end'],
                'movement' => $period['movement'],
                'evolution' => $metrics->monthlyEvolution($now),
            ],
            'churn' => [
                'customer_rate' => $period['customer_churn_rate'],
                'gross_revenue_rate' => $period['gross_revenue_churn_rate'],
                'net_revenue_rate' => $period['net_revenue_churn_rate'],
            ],
            'revenue' => $payments,
            'conversion' => $this->conversion($filters),
            'alerts' => $this->alerts($filters, $subscriptions, $now),
        ];
    }

    /**
     * @param  Filters  $filters
     * @return array<string, mixed>
     */
    public function finance(array $filters, int $page): array
    {
        [$where, $bindings] = $this->transactionScope($filters);

        $rows = DB::select(
            "select t.id, t.subscription_id, t.provider, t.is_simulated, t.provider_reference, t.amount, t.currency, t.status,
                    t.failure_reason, t.occurred_at, s.plan_code, s.customer_name, s.customer_email, count(*) over () as total_count
               from admin.billing_transactions() t
               join admin.subscription_customers() s on s.subscription_id = t.subscription_id
              where {$where}
              order by t.occurred_at desc, t.id
              limit ? offset ?",
            [...$bindings, self::PER_PAGE, ($page - 1) * self::PER_PAGE],
        );

        $byPlan = DB::select(
            "select s.plan_code, s.plan_name, count(*) filter (where t.status = 'succeeded') as paid_count,
                    coalesce(sum(t.amount) filter (where t.status = 'succeeded'), 0) as paid_amount,
                    coalesce(sum(t.amount) filter (where t.status = 'refunded'), 0) as refunded_amount
               from admin.billing_transactions() t
               join admin.subscription_customers() s on s.subscription_id = t.subscription_id
              where {$where}
              group by s.plan_code, s.plan_name order by paid_amount desc",
            $bindings,
        );

        $byMonth = DB::select(
            "select to_char(date_trunc('month', t.occurred_at at time zone 'America/Sao_Paulo'), 'YYYY-MM') as month,
                    coalesce(sum(t.amount) filter (where t.status = 'succeeded'), 0) as paid_amount,
                    coalesce(sum(t.amount) filter (where t.status = 'refunded'), 0) as refunded_amount,
                    count(*) filter (where t.status = 'failed') as failed_count
               from admin.billing_transactions() t
               join admin.subscription_customers() s on s.subscription_id = t.subscription_id
              where {$where}
              group by 1 order by 1",
            $bindings,
        );

        $webhooks = DB::select(
            'select w.id, w.provider, w.event_type, w.processing_status, w.processing_note, w.received_at, w.processed_at
               from admin.billing_webhook_events() w
              where w.received_at >= ? and w.received_at < ?
                and w.provider '.($filters['simulated'] ? "= 'simulated'" : "<> 'simulated'")."
                and w.processing_status in ('failed', 'ignored', 'received')
              order by w.received_at desc limit 50",
            [$filters['from'], $filters['to']],
        );

        $total = (int) ($rows[0]->total_count ?? 0);

        return [
            'summary' => $this->paymentTotals($filters),
            'by_plan' => array_map(fn (object $row): array => [
                'plan_code' => $row->plan_code,
                'plan_name' => $row->plan_name,
                'paid_count' => (int) $row->paid_count,
                'paid_amount' => self::money($row->paid_amount),
                'refunded_amount' => self::money($row->refunded_amount),
            ], $byPlan),
            'by_month' => array_map(fn (object $row): array => [
                'month' => $row->month,
                'paid_amount' => self::money($row->paid_amount),
                'refunded_amount' => self::money($row->refunded_amount),
                'failed_count' => (int) $row->failed_count,
            ], $byMonth),
            'transactions' => new LengthAwarePaginator(array_map(fn (object $row): array => [
                'id' => $row->id,
                'subscription_id' => $row->subscription_id,
                'customer_name' => $row->customer_name,
                'customer_email' => $row->customer_email,
                'plan_code' => $row->plan_code,
                'provider' => $row->provider,
                'is_simulated' => (bool) $row->is_simulated,
                'provider_reference' => $row->provider_reference,
                'amount' => self::money($row->amount),
                'currency' => $row->currency,
                'status' => $row->status,
                'failure_reason' => $row->failure_reason,
                'occurred_at' => CarbonImmutable::parse($row->occurred_at)->toIso8601String(),
            ], $rows), $total, self::PER_PAGE, $page),
            'webhook_issues' => array_map(fn (object $row): array => [
                'id' => $row->id,
                'provider' => $row->provider,
                'event_type' => $row->event_type,
                'status' => $row->processing_status,
                'note' => $row->processing_note,
                'received_at' => CarbonImmutable::parse($row->received_at)->toIso8601String(),
            ], $webhooks),
        ];
    }

    /**
     * Eventos (valor mensal por transição) do universo filtrado.
     *
     * @param  Filters  $filters
     * @return list<array<string, mixed>>
     */
    private function events(array $filters): array
    {
        [$scope, $bindings] = $this->subscriptionScope($filters, 's');

        return array_map(fn (object $row): array => (array) $row, DB::select(
            "select e.subscription_id, e.tenant_id, coalesce(e.monthly_amount, 0) as monthly_amount, e.occurred_at
               from admin.billing_subscription_events() e
               join admin.billing_subscriptions() s on s.id = e.subscription_id
               join billing.plans p on p.id = s.plan_id
              where {$scope}
              order by e.occurred_at, e.id",
            $bindings,
        ));
    }

    /**
     * @param  Filters  $filters
     * @return list<object>
     */
    private function subscriptionRows(array $filters): array
    {
        [$scope, $bindings] = $this->subscriptionScope($filters, 's');

        return DB::select(
            "select s.id, s.status, s.cancel_at, s.current_period_end, s.created_at
               from admin.billing_subscriptions() s join billing.plans p on p.id = s.plan_id
              where {$scope}",
            $bindings,
        );
    }

    /**
     * @param  Filters  $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function subscriptionScope(array $filters, string $alias): array
    {
        $where = ["{$alias}.is_simulated = ?"];
        $bindings = [$filters['simulated']];

        if (filled($filters['plan'] ?? null)) {
            $where[] = 'p.code = ?';
            $bindings[] = $filters['plan'];
        }

        if (filled($filters['origin'] ?? null)) {
            $site = "exists (select 1 from sales.checkout_intents ci where ci.tenant_id = {$alias}.tenant_id and ci.status in ('paid', 'activated'))";
            $where[] = $filters['origin'] === 'site' ? $site : "not {$site}";
        }

        return [implode(' and ', $where), $bindings];
    }

    /**
     * @param  Filters  $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function transactionScope(array $filters): array
    {
        $where = ['t.is_simulated = ?', 't.occurred_at >= ?', 't.occurred_at < ?'];
        $bindings = [$filters['simulated'], $filters['from'], $filters['to']];

        if (filled($filters['plan'] ?? null)) {
            $where[] = 's.plan_code = ?';
            $bindings[] = $filters['plan'];
        }
        if (filled($filters['status'] ?? null)) {
            $where[] = 't.status = ?';
            $bindings[] = $filters['status'];
        }
        if (filled($filters['origin'] ?? null)) {
            $where[] = $filters['origin'] === 'site' ? 's.site_origin' : 'not s.site_origin';
        }

        return [implode(' and ', $where), $bindings];
    }

    /**
     * @param  Filters  $filters
     * @return array<string, mixed>
     */
    private function paymentTotals(array $filters): array
    {
        [$where, $bindings] = $this->transactionScope([...$filters, 'status' => null]);

        $row = DB::selectOne(
            "select count(*) filter (where t.status = 'succeeded') as paid_count,
                    coalesce(sum(t.amount) filter (where t.status = 'succeeded'), 0) as paid_amount,
                    count(*) filter (where t.status = 'pending') as pending_count,
                    coalesce(sum(t.amount) filter (where t.status = 'pending'), 0) as pending_amount,
                    count(*) filter (where t.status = 'failed') as failed_count,
                    coalesce(sum(t.amount) filter (where t.status = 'failed'), 0) as failed_amount,
                    count(*) filter (where t.status = 'refunded') as refunded_count,
                    coalesce(sum(t.amount) filter (where t.status = 'refunded'), 0) as refunded_amount,
                    count(*) as charges_count
               from admin.billing_transactions() t
               join admin.subscription_customers() s on s.subscription_id = t.subscription_id
              where {$where}",
            $bindings,
        );

        return [
            'charges_count' => (int) $row->charges_count,
            'received' => ['count' => (int) $row->paid_count, 'amount' => self::money($row->paid_amount)],
            'pending' => ['count' => (int) $row->pending_count, 'amount' => self::money($row->pending_amount)],
            'declined' => ['count' => (int) $row->failed_count, 'amount' => self::money($row->failed_amount)],
            'refunded' => ['count' => (int) $row->refunded_count, 'amount' => self::money($row->refunded_amount)],
            // Recebido menos estornado no período.
            'net_received' => bcsub(self::money($row->paid_amount), self::money($row->refunded_amount), 2),
        ];
    }

    /** @param  Filters  $filters */
    private function cancellationRequests(array $filters): int
    {
        [$scope, $bindings] = $this->subscriptionScope($filters, 's');

        return (int) DB::scalar(
            "select count(distinct e.subscription_id) from admin.billing_subscription_events() e
               join admin.billing_subscriptions() s on s.id = e.subscription_id join billing.plans p on p.id = s.plan_id
              where {$scope} and e.reason in ('cancel_requested', 'account_deletion') and e.occurred_at >= ? and e.occurred_at < ?",
            [...$bindings, $filters['from'], $filters['to']],
        );
    }

    /** Encerramentos de quem já pagou (pendente → cancelada não conta). */
    private function effectiveCancellations(array $filters): int
    {
        [$scope, $bindings] = $this->subscriptionScope($filters, 's');

        return (int) DB::scalar(
            "select count(*) from admin.billing_subscription_events() e
               join admin.billing_subscriptions() s on s.id = e.subscription_id join billing.plans p on p.id = s.plan_id
              where {$scope} and e.to_status in ('canceled', 'expired') and e.from_status in ('active', 'past_due', 'suspended')
                and e.occurred_at >= ? and e.occurred_at < ?",
            [...$bindings, $filters['from'], $filters['to']],
        );
    }

    /**
     * Conversão do funil no período: intenções identificadas que pagaram.
     *
     * @param  Filters  $filters
     * @return array<string, mixed>
     */
    private function conversion(array $filters): array
    {
        $row = DB::selectOne(
            "select count(*) as identified, count(*) filter (where paid_at is not null and status <> 'requires_review') as paid
               from sales.checkout_intents where is_simulated = ? and created_at >= ? and created_at < ?",
            [$filters['simulated'], $filters['from'], $filters['to']],
        );

        return [
            'identified' => (int) $row->identified,
            'paid' => (int) $row->paid,
            'rate' => (int) $row->identified === 0 ? null : bcdiv(bcmul((string) $row->paid, '100', 4), (string) $row->identified, 2),
        ];
    }

    /**
     * @param  Filters  $filters
     * @param  list<object>  $subscriptions
     * @return list<array{level: string, code: string, message: string}>
     */
    private function alerts(array $filters, array $subscriptions, CarbonImmutable $now): array
    {
        $alerts = [];
        $pastDue = count(array_filter($subscriptions, fn (object $row): bool => $row->status === 'past_due'));
        $endingSoon = count(array_filter($subscriptions, fn (object $row): bool => $row->cancel_at !== null
            && ! in_array($row->status, ['canceled', 'expired'], true)
            && CarbonImmutable::parse($row->cancel_at)->between($now, $now->addDays(7))));
        $failedWebhooks = (int) DB::scalar(
            "select count(*) from admin.billing_webhook_events() where processing_status = 'failed' and provider ".($filters['simulated'] ? "= 'simulated'" : "<> 'simulated'"),
        );
        $stalePending = (int) DB::scalar(
            "select count(*) from admin.billing_subscriptions() where is_simulated = ? and status = 'pending' and created_at < ?",
            [$filters['simulated'], $now->subDays(2)],
        );

        if ($pastDue > 0) {
            $alerts[] = ['level' => 'warning', 'code' => 'past_due', 'message' => "{$pastDue} assinatura(s) com pagamento pendente."];
        }
        if ($endingSoon > 0) {
            $alerts[] = ['level' => 'info', 'code' => 'cancel_soon', 'message' => "{$endingSoon} cancelamento(s) agendado(s) para os próximos 7 dias."];
        }
        if ($failedWebhooks > 0) {
            $alerts[] = ['level' => 'danger', 'code' => 'webhook_failed', 'message' => "{$failedWebhooks} evento(s) do provedor com falha de processamento."];
        }
        if ($stalePending > 0) {
            $alerts[] = ['level' => 'info', 'code' => 'stale_pending', 'message' => "{$stalePending} assinatura(s) aguardando o primeiro pagamento há mais de 2 dias."];
        }

        return $alerts;
    }

    /** Contas de motoristas não excluídas (cadastros, com ou sem assinatura). */
    private function accountCount(): int
    {
        return (int) (json_decode((string) DB::scalar('select admin.billing_indicators(now())'), true)['accounts'] ?? 0);
    }

    /**
     * @param  list<object>  $rows
     * @return array<string, int>
     */
    private function countBy(array $rows, string $column): array
    {
        $counts = ['pending' => 0, 'active' => 0, 'past_due' => 0, 'suspended' => 0, 'canceled' => 0, 'expired' => 0];
        foreach ($rows as $row) {
            $counts[$row->{$column}] = ($counts[$row->{$column}] ?? 0) + 1;
        }

        return $counts;
    }

    private static function money(string|float|int|null $value): string
    {
        return bcadd((string) ($value ?? 0), '0', 2);
    }
}
