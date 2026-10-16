<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Reconciliation;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** Cada regra de conciliação detecta a divergência correspondente. */
final class ReconciliationTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config(['n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.billing.simulated_webhook_secret' => 'segredo-conciliacao']);
        Notification::fake();
        $this->activeTestPlan('conciliacao-mensal', '29.90');
        $this->travelTo('2027-03-10 12:00:00');
        $this->driver = $this->registerDriver();
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'conciliacao-mensal', 'accept_terms' => true])->assertCreated();
        app(SimulatedProviderEvents::class)->emit($this->subscription(), ProviderEventType::PaymentSucceeded, ['payment_reference' => 'sim_pay_1']);
    }

    public function test_consistent_subscription_has_no_divergence(): void
    {
        $this->assertSame([], app(Reconciliation::class)->run(true));
        $this->artisan('n1rota:billing:reconcile --simulados')->expectsOutputToContain('nenhuma divergência')->assertSuccessful();
    }

    public function test_amount_mismatch_and_duplicate_charge(): void
    {
        $this->asTenantOf($this->driver, fn () => DB::table('billing.payment_transactions')->update(['amount' => '19.90']));
        $this->travel(3)->days();
        app(SimulatedProviderEvents::class)->emit($this->subscription(), ProviderEventType::PaymentSucceeded, ['payment_reference' => 'sim_pay_2']);

        $codes = array_column(app(Reconciliation::class)->run(true), 'code');
        $this->assertContains('amount_mismatch', $codes);
        $this->assertContains('duplicate_charge', $codes);
        $this->artisan('n1rota:billing:reconcile --simulados')->assertFailed();
    }

    public function test_expired_period_and_unapplied_payment(): void
    {
        $this->travelTo('2027-04-12 12:00:00');
        $this->assertContains('active_period_expired', array_column(app(Reconciliation::class)->run(true), 'code'));

        $this->asTenantOf($this->driver, fn () => DB::table('billing.subscriptions')->update(['status' => 'past_due']));
        $this->assertContains('payment_not_applied', array_column(app(Reconciliation::class)->run(true), 'code'));
    }

    public function test_failed_webhook_is_reported(): void
    {
        DB::table('billing.payment_events')->update(['processing_status' => 'failed']);

        $this->assertContains('webhook_failed', array_column(app(Reconciliation::class)->run(true), 'code'));
    }

    private function subscription(): Subscription
    {
        return $this->asTenantOf($this->driver, fn () => Subscription::withoutGlobalScope(TenantScope::class)->with('plan')->sole());
    }
}
