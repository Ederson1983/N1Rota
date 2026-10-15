<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Central do assinante: cancelamento solicitado × efetivo, efeito no acesso
 * e encerramento pelo provedor (simulado), sempre pela máquina de estados.
 */
final class SubscriptionCancellationTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'n1rota.billing.gateway' => SimulatedGateway::NAME,
            'n1rota.billing.simulated_webhook_secret' => 'segredo-de-teste-do-webhook',
            'n1rota.billing.enforce' => true,
        ]);
        DB::connection(config('n1rota.database.migrations_connection'))->statement(
            "insert into billing.plans (id, code, name, price_amount, currency, billing_interval, status, created_at, updated_at)
             values (gen_random_uuid(), 'teste-mensal', 'Plano de teste', 10.00, 'BRL', 'month', 'active', now(), now()) on conflict (code) do nothing",
        );

        $this->travelTo('2026-10-12 10:00:00');
        $this->driver = $this->registerDriver();
    }

    public function test_active_subscription_cancels_at_period_end_and_keeps_access_until_then(): void
    {
        $this->activeSubscription();

        $this->cancel(['confirm' => false])->assertUnprocessable();
        $this->cancel()
            ->assertOk()
            ->assertJsonPath('data.outcome', 'scheduled')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.cancellation.effective_at', '2026-11-12T10:00:00+00:00')
            ->assertJsonPath('data.cancellation.source', 'user')
            ->assertJsonPath('data.next_charge_at', null)
            ->assertJsonPath('data.actions.can_cancel', false)
            ->assertJsonPath('data.actions.can_revoke_cancellation', true)
            ->assertJsonPath('data.history.2.reason', 'cancel_requested');
        $this->cancel()->assertConflict();

        // Até o fim do período pago o acesso continua completo.
        $this->billing()->assertJsonPath('data.access.level', 'full');

        // Na data, o acesso passa a leitura mesmo antes do aviso do provedor.
        $this->travelTo('2026-11-12 10:00:01');
        $this->billing()->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.access.reason', 'subscription_canceled');

        // O provedor (simulado) efetiva o encerramento; repetir não duplica.
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->billing()
            ->assertJsonPath('data.subscription.status', 'canceled')
            ->assertJsonPath('data.subscription.history.3.to_status', 'canceled')
            ->assertJsonPath('data.subscription.history.3.source', 'provider')
            ->assertJsonCount(4, 'data.subscription.history');
    }

    public function test_scheduled_cancellation_can_be_revoked_before_the_date(): void
    {
        $this->activeSubscription();
        $this->cancel()->assertOk();

        $this->actingAsDriver($this->driver)->deleteJson('/api/v1/billing/subscription/cancellation')
            ->assertOk()
            ->assertJsonPath('data.cancellation.requested_at', null)
            ->assertJsonPath('data.next_charge_at', '2026-11-12T10:00:00+00:00')
            ->assertJsonPath('data.history.3.reason', 'cancel_revoked');

        $this->travelTo('2026-11-13 10:00:00');
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->assertSame('active', $this->subscription()->status->value);
    }

    public function test_pending_subscription_is_canceled_immediately(): void
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'teste-mensal'])->assertCreated();

        $this->cancel()->assertOk()->assertJsonPath('data.outcome', 'canceled')->assertJsonPath('data.status', 'canceled');
        $this->cancel()->assertNotFound();
    }

    public function test_nothing_changes_when_the_provider_is_unavailable(): void
    {
        $this->activeSubscription();
        config(['n1rota.billing.gateway' => null]);

        $this->cancel()->assertStatus(503)->assertJsonPath('error.code', 'provider_unavailable');
        $this->assertNull($this->subscription()->cancel_requested_at);
    }

    public function test_another_tenant_cannot_cancel_someone_elses_subscription(): void
    {
        $this->activeSubscription();
        $other = $this->registerDriver();

        $this->app['auth']->forgetGuards();
        $this->actingAsDriver($other)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])->assertNotFound();
        $this->assertNull($this->subscription()->cancel_requested_at);
    }

    private function activeSubscription(): void
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'teste-mensal'])->assertCreated();
        $this->assertSame('processed', app(SimulatedProviderEvents::class)->emit($this->subscription(), ProviderEventType::PaymentSucceeded));
    }

    private function subscription(): Subscription
    {
        return $this->asTenantOf($this->driver, fn () => Subscription::withoutGlobalScope(TenantScope::class)->with('plan')->sole());
    }

    /** @param  array<string, mixed>  $body */
    private function cancel(array $body = ['confirm' => true]): TestResponse
    {
        return $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', $body);
    }

    private function billing(): TestResponse
    {
        return $this->actingAsDriver($this->driver)->getJson('/api/v1/billing/subscription');
    }
}
