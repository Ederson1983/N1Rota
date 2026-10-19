<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\Reconciliation;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Cenários comerciais obrigatórios com o provedor SIMULADO e relógio
 * controlado: aprovação, recusa, pendência, atrasos, duplicidade, ordem
 * trocada, estorno, cancelamento (pedido, agendado, efetivo), desistência,
 * renovação, inadimplência, reativação e tentativa de ativação sem pagamento.
 * Nada aqui é cobrança real.
 */
final class SubscriptionScenariosTest extends TestCase
{
    use RefreshTestDatabase;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'n1rota.billing.gateway' => SimulatedGateway::NAME,
            'n1rota.billing.simulated_webhook_secret' => 'segredo-dos-cenarios',
            'n1rota.billing.enforce' => true,
        ]);
        Notification::fake();
        $this->activeTestPlan('cenarios-mensal', '29.90');
        $this->travelTo('2027-01-31 10:00:00');
        $this->driver = $this->registerDriver(email: 'cenarios@example.com');
    }

    public function test_first_payment_activates_with_anchor_day_and_february_renewal(): void
    {
        $this->subscribe();
        $this->event(ProviderEventType::PaymentSucceeded); // 1. primeiro pagamento aprovado

        $this->billing()
            ->assertJsonPath('data.access.level', 'full')
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.contract.billing_anchor_day', 31)
            ->assertJsonPath('data.subscription.next_charge_at', '2027-02-28T10:00:00+00:00')
            ->assertJsonPath('data.subscription.transactions.0.kind', 'first_payment');

        // 12. renovação mensal aprovada pelo provedor (maintain faz o papel dele), sem cobrar duas vezes.
        $this->travelTo('2027-02-28 10:00:01');
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->billing()
            ->assertJsonPath('data.subscription.next_charge_at', '2027-03-31T10:00:00+00:00')
            ->assertJsonPath('data.subscription.transactions.0.kind', 'renewal')
            ->assertJsonCount(2, 'data.subscription.transactions');
        Notification::assertSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($n) => $n->kind === SubscriptionUpdateNotification::RENEWED);
        $this->assertSame([], app(Reconciliation::class)->run(true));
    }

    public function test_declined_pending_late_approval_duplicates_and_out_of_order(): void
    {
        $this->subscribe();
        $this->event(ProviderEventType::PaymentFailed);                    // 2. recusado: segue aguardando
        $this->assertSame('pending', $this->subscription()->status->value);
        $this->event(ProviderEventType::PaymentPending, ['payment_reference' => 'sim_pay_tardio']); // 3. pendente
        $this->assertSame('pending', $this->subscription()->status->value);
        $this->billing()->assertJsonPath('data.access.level', 'read_only');

        // 4. aprovação atrasada do mesmo pagamento
        $this->travel(2)->hours();
        $this->event(ProviderEventType::PaymentSucceeded, ['payment_reference' => 'sim_pay_tardio', 'event_id' => 'evt_aprovado']);
        $this->assertSame('active', $this->subscription()->status->value);

        // 5. duas notificações iguais: a segunda é descartada
        $this->assertSame('duplicate', $this->event(ProviderEventType::PaymentSucceeded, ['payment_reference' => 'sim_pay_tardio', 'event_id' => 'evt_aprovado']));
        // 6. evento antigo chegando depois não regride o estado
        $this->assertSame('ignored', $this->event(ProviderEventType::PaymentFailed, ['occurred_at' => now()->subHours(3)->toImmutable()]));
        $this->assertSame('active', $this->subscription()->status->value);
        $this->assertSame(1, (int) $this->asTenantOf($this->driver, fn () => DB::table('billing.payment_transactions')->where('status', 'succeeded')->count()));
    }

    public function test_full_refund_is_flagged_by_reconciliation_until_access_is_adjusted(): void
    {
        $this->subscribe();
        $reference = 'sim_pay_estorno';
        $this->event(ProviderEventType::PaymentSucceeded, ['payment_reference' => $reference]);

        $this->event(ProviderEventType::PaymentRefunded, ['payment_reference' => $reference]); // 7. estorno integral
        $this->billing()->assertJsonPath('data.subscription.transactions.0.status', 'refunded');
        Notification::assertSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($n) => $n->kind === SubscriptionUpdateNotification::REFUNDED);

        $codes = array_column(app(Reconciliation::class)->run(true), 'code');
        $this->assertContains('refund_still_active', $codes);
        $this->assertContains('active_without_payment', $codes);
        // Universo real não é afetado por dados simulados.
        $this->assertSame([], app(Reconciliation::class)->run(false));
    }

    public function test_cancellation_requested_scheduled_effective_and_reactivation(): void
    {
        $this->subscribe();
        $this->event(ProviderEventType::PaymentSucceeded);

        // 8–9. pedido e agendamento: acesso até o fim do período pago, sem nova cobrança
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])
            ->assertOk()->assertJsonPath('data.outcome', 'scheduled')->assertJsonPath('data.next_charge_at', null);
        Notification::assertSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($n) => $n->kind === SubscriptionUpdateNotification::CANCELLATION_SCHEDULED);

        // Vencimento: nada é renovado; o cancelamento é efetivado (10).
        $this->travelTo('2027-02-28 10:00:01');
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->assertSame('canceled', $this->subscription()->status->value);
        $this->assertSame(1, (int) $this->asTenantOf($this->driver, fn () => DB::table('billing.payment_transactions')->count()));
        $this->billing()->assertJsonPath('data.access.level', 'read_only');
        Notification::assertSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($n) => $n->kind === SubscriptionUpdateNotification::ENDED);

        // 15. reativação permitida: nova assinatura e novo pagamento (não "desfaz" o encerramento).
        $this->subscribe()->assertCreated();
        $this->event(ProviderEventType::PaymentSucceeded);
        $this->billing()->assertJsonPath('data.subscription.status', 'active')->assertJsonPath('data.access.level', 'full');
        $this->assertSame(2, (int) $this->asTenantOf($this->driver, fn () => DB::table('billing.subscriptions')->count()));
    }

    public function test_withdrawal_within_seven_days_ends_now_and_refunds(): void
    {
        $this->subscribe();
        $this->event(ProviderEventType::PaymentSucceeded);
        $this->billing()->assertJsonPath('data.subscription.actions.can_withdraw', true);

        // 11. desistência no prazo legal
        $this->travel(5)->days();
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/withdrawal', ['confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled')
            ->assertJsonPath('data.transactions.0.status', 'refunded')
            ->assertJsonPath('data.history.2.reason', 'withdrawal');
    }

    public function test_withdrawal_after_seven_days_is_refused_but_cancellation_remains(): void
    {
        $this->subscribe();
        $this->event(ProviderEventType::PaymentSucceeded);

        $this->travel(8)->days();
        $this->billing()->assertJsonPath('data.subscription.actions.can_withdraw', false);
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/withdrawal', ['confirm' => true])
            ->assertConflict()
            ->assertJsonPath('error.message', 'O prazo de 7 dias para desistir da contratação terminou. Você ainda pode cancelar a renovação.');
        $this->assertSame('active', $this->subscription()->status->value);
    }

    public function test_declined_renewal_then_recovery_after_delinquency(): void
    {
        $this->subscribe();
        $this->event(ProviderEventType::PaymentSucceeded);

        // 13. renovação recusada → pagamento pendente; acesso completo durante a tolerância de 7 dias
        $this->travelTo('2027-02-28 10:00:01');
        $this->artisan('n1rota:billing:maintain --recusar-renovacoes')->assertSuccessful();
        $this->assertSame('past_due', $this->subscription()->status->value);
        $this->billing()->assertJsonPath('data.access.level', 'full')->assertJsonPath('data.access.reason', 'grace_period');
        Notification::assertSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($n) => $n->kind === SubscriptionUpdateNotification::PAYMENT_FAILED);

        // 13b. passada a tolerância: suspensão parcial (somente consulta e exportação)
        $this->travelTo('2027-03-08 10:00:01');
        $this->billing()->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.access.reason', 'payment_overdue');

        // 14. recuperação: nova tentativa aprovada reativa e mantém o dia-âncora
        $this->travelTo('2027-03-03 10:00:01');
        $this->event(ProviderEventType::PaymentSucceeded);
        $this->billing()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.access.level', 'full')
            ->assertJsonPath('data.subscription.next_charge_at', '2027-03-31T10:00:00+00:00');
    }

    public function test_activation_without_valid_payment_is_impossible(): void
    {
        $this->subscribe();

        // 16. tentativa de ativar sem pagamento: webhook sem assinatura válida e campos do navegador
        $body = json_encode(['id' => 'forjado', 'type' => 'payment_succeeded', 'subscription_ref' => $this->subscription()->provider_subscription_ref]);
        $this->call('POST', '/api/v1/billing/webhooks/simulated', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body)
            ->assertUnauthorized();
        // Campos do navegador são ignorados: o reenvio só retoma a mesma assinatura pendente.
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'cenarios-mensal', 'accept_terms' => true, 'status' => 'active'])
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $this->assertSame('pending', $this->subscription()->status->value);
        $this->billing()->assertJsonPath('data.access.level', 'read_only');
    }

    public function test_subscribing_in_app_requires_explicit_acceptance(): void
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'cenarios-mensal'])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.accept_terms.0', 'Para assinar, aceite os Termos de Uso, a Política de Privacidade e o Contrato de Assinatura.');
    }

    private function subscribe(): TestResponse
    {
        return $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'cenarios-mensal', 'accept_terms' => true]);
    }

    /** @param  array<string, mixed>  $options */
    private function event(ProviderEventType $type, array $options = []): string
    {
        return app(SimulatedProviderEvents::class)->emit($this->subscription(), $type, $options);
    }

    private function subscription(): Subscription
    {
        return $this->asTenantOf($this->driver, fn () => Subscription::withoutGlobalScope(TenantScope::class)
            ->with('plan')->orderByDesc('created_at')->first());
    }

    private function billing(): TestResponse
    {
        return $this->actingAsDriver($this->driver)->getJson('/api/v1/billing/subscription');
    }
}
