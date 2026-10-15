<?php

namespace Tests\Unit\Admin;

use App\Domain\Admin\Metrics\SaasMetrics;
use App\Domain\Billing\Models\Subscription;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** MRR, movimentação e churn calculados a partir do histórico de transições. */
final class SaasMetricsTest extends TestCase
{
    private const START = '2026-09-01 00:00:00';

    private const END = '2026-10-01 00:00:00';

    #[Test]
    public function empty_history_has_zero_mrr_and_no_rates(): void
    {
        $period = (new SaasMetrics([]))->period(self::at(self::START), self::at(self::END));

        $this->assertSame('0.00', $period['mrr_start']);
        $this->assertSame('0.00', $period['mrr_end']);
        $this->assertNull($period['customer_churn_rate']);
        $this->assertNull($period['gross_revenue_churn_rate']);
        $this->assertNull($period['net_revenue_churn_rate']);
    }

    #[Test]
    public function pending_subscription_generates_no_mrr_until_paid(): void
    {
        $metrics = new SaasMetrics([
            self::event('s1', 't1', '0', '2026-09-10'),     // aguardando pagamento
            self::event('s1', 't1', '49.90', '2026-09-12'), // pagamento aprovado
        ]);

        $this->assertSame('0.00', $metrics->mrrAt(self::at('2026-09-11')));
        $this->assertSame('49.90', $metrics->mrrAt(self::at('2026-09-12 12:00:00')));

        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $this->assertSame('49.90', $period['movement']['new']);
        $this->assertSame(1, $period['customers']['new']);
        $this->assertNull($period['customer_churn_rate'], 'sem clientes pagantes no início não há base');
    }

    #[Test]
    public function renewal_keeps_mrr_without_movement(): void
    {
        $metrics = new SaasMetrics([
            self::event('s1', 't1', '49.90', '2026-08-12'),
            self::event('s1', 't1', '49.90', '2026-09-12'), // renovação
        ]);

        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $this->assertSame('49.90', $period['mrr_start']);
        $this->assertSame('49.90', $period['mrr_end']);
        $this->assertSame(['new' => '0.00', 'reactivation' => '0.00', 'expansion' => '0.00', 'contraction' => '0.00', 'churned' => '0.00'], $period['movement']);
        $this->assertSame('0.00', $period['customer_churn_rate']);
    }

    #[Test]
    public function cancellation_churns_customer_and_revenue(): void
    {
        $metrics = new SaasMetrics([
            self::event('s1', 't1', '50.00', '2026-08-01'),
            self::event('s2', 't2', '50.00', '2026-08-01'),
            self::event('s2', 't2', '50.00', '2026-09-05'), // cancelamento solicitado: segue pagante até o fim
            self::event('s2', 't2', '0', '2026-09-20'),     // cancelamento efetivo
        ]);

        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $this->assertSame('100.00', $period['mrr_start']);
        $this->assertSame('50.00', $period['mrr_end']);
        $this->assertSame('50.00', $period['movement']['churned']);
        $this->assertSame('50.00', $period['customer_churn_rate']);
        $this->assertSame('50.00', $period['gross_revenue_churn_rate']);
        $this->assertSame('50.00', $period['net_revenue_churn_rate']);
    }

    #[Test]
    public function returning_customer_counts_as_reactivation_not_new(): void
    {
        $metrics = new SaasMetrics([
            self::event('s1', 't1', '30.00', '2026-06-01'),
            self::event('s1', 't1', '0', '2026-07-01'),     // cancelou
            self::event('s2', 't1', '30.00', '2026-09-15'), // voltou com nova assinatura
        ]);

        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $this->assertSame('30.00', $period['movement']['reactivation']);
        $this->assertSame('0.00', $period['movement']['new']);
        $this->assertSame(1, $period['customers']['reactivation']);
    }

    #[Test]
    public function upgrade_and_downgrade_move_expansion_and_contraction(): void
    {
        $metrics = new SaasMetrics([
            self::event('s1', 't1', '30.00', '2026-08-01'),
            self::event('s1', 't1', '0', '2026-09-10'),     // troca de plano: encerra o antigo
            self::event('s2', 't1', '60.00', '2026-09-10'), // e abre o maior
            self::event('s3', 't2', '60.00', '2026-08-01'),
            self::event('s3', 't2', '45.00', '2026-09-15'), // downgrade
        ]);

        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $this->assertSame('30.00', $period['movement']['expansion']);
        $this->assertSame('15.00', $period['movement']['contraction']);
        $this->assertSame('16.66', $period['gross_revenue_churn_rate']);  // 15 / 90
        $this->assertSame('-16.66', $period['net_revenue_churn_rate']);   // (15 − 30) / 90
        $this->assertSame('0.00', $period['customer_churn_rate']);
    }

    #[Test]
    public function past_due_keeps_mrr_and_suspension_removes_it(): void
    {
        $metrics = new SaasMetrics([
            self::event('s1', 't1', '40.00', '2026-08-01'),
            self::event('s1', 't1', '40.00', '2026-09-02'), // pagamento pendente (inadimplência)
            self::event('s2', 't2', '40.00', '2026-08-01'),
            self::event('s2', 't2', '40.00', '2026-09-02'),
            self::event('s2', 't2', '0', '2026-09-20'),     // suspensa
        ]);

        $this->assertSame('80.00', $metrics->mrrAt(self::at('2026-09-10')));
        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $this->assertSame('40.00', $period['mrr_end']);
        $this->assertSame(1, $period['customers']['churned']);
    }

    #[Test]
    public function movement_reconciles_start_and_end_mrr(): void
    {
        $metrics = new SaasMetrics([
            self::event('a', 'ta', '10.00', '2026-08-01'),
            self::event('a', 'ta', '0', '2026-09-03'),
            self::event('b', 'tb', '20.00', '2026-08-01'),
            self::event('b', 'tb', '35.00', '2026-09-03'),
            self::event('c', 'tc', '25.00', '2026-09-04'),
            self::event('d', 'td', '50.00', '2026-08-01'),
            self::event('d', 'td', '40.00', '2026-09-05'),
        ]);

        $period = $metrics->period(self::at(self::START), self::at(self::END));
        $m = $period['movement'];
        $expected = bcsub(bcadd(bcadd(bcadd($period['mrr_start'], $m['new'], 2), $m['reactivation'], 2), $m['expansion'], 2), bcadd($m['contraction'], $m['churned'], 2), 2);

        $this->assertSame($period['mrr_end'], $expected);
    }

    #[Test]
    public function monthly_evolution_lists_twelve_month_ends(): void
    {
        $metrics = new SaasMetrics([self::event('s1', 't1', '12.00', '2026-08-15')]);

        $series = $metrics->monthlyEvolution(self::at('2026-10-15 12:00:00'));

        $this->assertCount(12, $series);
        $this->assertSame(['month' => '2025-11', 'mrr' => '0.00'], $series[0]);
        $this->assertSame(['month' => '2026-08', 'mrr' => '12.00'], $series[9]);
        $this->assertSame(['month' => '2026-10', 'mrr' => '12.00'], $series[11]);
    }

    #[Test]
    public function annual_plan_is_normalized_to_a_twelfth(): void
    {
        $subscription = new Subscription;
        $subscription->price_amount = '599.00';
        $subscription->billing_interval = 'year';
        $this->assertSame('49.91', $subscription->monthlyAmount());

        $subscription->billing_interval = 'month';
        $this->assertSame('599.00', $subscription->monthlyAmount());
    }

    /** @return array{subscription_id: string, tenant_id: string, monthly_amount: string, occurred_at: string} */
    private static function event(string $subscription, string $tenant, string $amount, string $at): array
    {
        return ['subscription_id' => $subscription, 'tenant_id' => $tenant, 'monthly_amount' => $amount, 'occurred_at' => $at.(strlen($at) === 10 ? ' 12:00:00' : '')];
    }

    private static function at(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }
}
