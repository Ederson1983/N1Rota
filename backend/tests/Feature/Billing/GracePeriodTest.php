<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\AccessLevel;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\SubscriptionAccess;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Tolerância de 7 dias após o vencimento, contados a partir do dia seguinte
 * no horário de Brasília, e suspensão parcial depois dela.
 */
final class GracePeriodTest extends TestCase
{
    private const DUE = '2026-11-18 00:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        config(['n1rota.billing.enforce' => true]);
    }

    /** @return iterable<string, array{string, string, AccessLevel, string}> */
    public static function moments(): iterable
    {
        yield 'antes do vencimento' => ['active', '2026-11-17 23:59:59', AccessLevel::Full, 'subscription_active'];
        yield 'dia do vencimento, cobrança em processamento' => ['active', '2026-11-18 15:00:00', AccessLevel::Full, 'grace_period'];
        yield '1º dia de tolerância (19), já em atraso' => ['past_due', '2026-11-19 08:00:00', AccessLevel::Full, 'grace_period'];
        yield '7º dia de tolerância (25), fim do dia' => ['past_due', '2026-11-25 23:59:59', AccessLevel::Full, 'grace_period'];
        yield '8º dia (26), 00h de Brasília' => ['past_due', '2026-11-26 00:00:00', AccessLevel::ReadOnly, 'payment_overdue'];
        yield 'ainda "ativa" sem aviso de atraso, passada a tolerância' => ['active', '2026-11-26 00:00:01', AccessLevel::ReadOnly, 'payment_overdue'];
        yield 'suspensa pelo provedor' => ['suspended', '2026-11-19 08:00:00', AccessLevel::ReadOnly, 'subscription_suspended'];
        yield 'aguardando o 1º pagamento' => ['pending', '2026-11-19 08:00:00', AccessLevel::ReadOnly, 'subscription_pending'];
    }

    #[DataProvider('moments')]
    public function test_access_around_the_due_date(string $status, string $nowInBrasilia, AccessLevel $level, string $reason): void
    {
        $subscription = $this->subscription($status);
        $access = SubscriptionAccess::evaluate($subscription, CarbonImmutable::parse($nowInBrasilia, 'America/Sao_Paulo'));

        $this->assertSame($level, $access->level);
        $this->assertSame($reason, $access->reason);
    }

    public function test_grace_end_is_midnight_in_brasilia_of_the_eighth_day(): void
    {
        $end = SubscriptionAccess::graceEndsAt(CarbonImmutable::parse(self::DUE, 'America/Sao_Paulo'));

        $this->assertSame('2026-11-26 00:00:00', $end->setTimezone('America/Sao_Paulo')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-26 03:00:00', $end->utc()->format('Y-m-d H:i:s'));
    }

    public function test_scheduled_cancellation_has_no_grace_after_the_paid_period(): void
    {
        $subscription = $this->subscription('active');
        $subscription->cancel_requested_at = CarbonImmutable::parse('2026-11-01 10:00:00', 'America/Sao_Paulo');
        $subscription->cancel_at = $subscription->current_period_end;

        $access = SubscriptionAccess::evaluate($subscription, CarbonImmutable::parse('2026-11-18 00:00:01', 'America/Sao_Paulo'));

        $this->assertSame(AccessLevel::ReadOnly, $access->level);
        $this->assertSame('subscription_canceled', $access->reason);
    }

    public function test_without_enforcement_everyone_has_full_access(): void
    {
        config(['n1rota.billing.enforce' => false]);

        $access = SubscriptionAccess::evaluate($this->subscription('past_due'), CarbonImmutable::parse('2027-01-01 00:00:00', 'America/Sao_Paulo'));

        $this->assertSame(AccessLevel::Full, $access->level);
    }

    private function subscription(string $status): Subscription
    {
        $subscription = new Subscription;
        $subscription->status = SubscriptionStatus::from($status);
        $subscription->current_period_start = CarbonImmutable::parse('2026-10-18 00:00:00', 'America/Sao_Paulo')->utc();
        $subscription->current_period_end = CarbonImmutable::parse(self::DUE, 'America/Sao_Paulo')->utc();

        return $subscription;
    }
}
