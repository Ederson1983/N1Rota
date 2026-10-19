<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Identity\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Assinaturas, máquina de estados e webhooks idempotentes, com o provedor
 * SIMULADO (sem pagamento real) e a role de runtime sujeita ao RLS.
 */
final class BillingTest extends TestCase
{
    use RefreshTestDatabase;

    private const SECRET = 'segredo-de-teste-do-webhook';

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'n1rota.billing.gateway' => SimulatedGateway::NAME,
            'n1rota.billing.simulated_webhook_secret' => self::SECRET,
            'n1rota.billing.enforce' => false,
        ]);

        // Planos de teste com valores do próprio teste (o sistema não define preços).
        $this->ensurePlan('teste-mensal', '10.00', 'month', 'active');
        $this->ensurePlan('teste-rascunho', '20.00', 'month', 'draft');

        $this->driver = $this->registerDriver();
    }

    public function test_without_subscription_billing_is_not_enforced_and_only_active_plans_are_offered(): void
    {
        $this->billing()
            ->assertOk()
            ->assertJsonPath('data.subscription', null)
            ->assertJsonPath('data.access.level', 'full')
            ->assertJsonPath('data.access.reason', 'billing_not_enforced')
            ->assertJsonPath('data.gateway.simulated', true)
            ->assertJsonPath('data.plans.0.code', 'teste-mensal')
            ->assertJsonCount(1, 'data.plans');
    }

    public function test_subscribing_creates_a_pending_simulated_subscription_with_history(): void
    {
        $this->subscribe()
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.is_simulated', true)
            ->assertJsonPath('data.history.0.to_status', 'pending')
            ->assertJsonPath('data.history.0.source', 'user')
            ->assertJsonPath('data.transactions', []);
        $id = $this->billing()->json('data.subscription.id');

        // Reenvio (clique duplo, nova tentativa) enquanto aguarda o pagamento: a mesma assinatura.
        $this->subscribe()->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertCount(1, $this->billing()->json('data.subscription.history'));

        // Já paga: nova contratação é conflito.
        $this->webhook('payment_succeeded', payment: ['amount' => '10.00']);
        $this->subscribe()->assertConflict();
    }

    public function test_draft_or_unknown_plans_cannot_be_subscribed(): void
    {
        $this->subscribe('teste-rascunho')->assertUnprocessable();
        $this->subscribe('nao-existe')->assertUnprocessable();
    }

    public function test_subscription_is_unavailable_without_a_configured_gateway(): void
    {
        config(['n1rota.billing.gateway' => null]);

        $this->subscribe()->assertStatus(503)->assertJsonPath('error.code', 'billing_unavailable');
        $this->billing()->assertJsonPath('data.gateway.available', false);
    }

    public function test_confirmed_payment_activates_with_provider_period_and_records_transaction(): void
    {
        $this->subscribe();

        $this->webhook('payment_succeeded', occurredAt: '2026-10-12T10:00:00Z', payment: ['amount' => '10.00'], period: ['2026-10-12T10:00:00Z', '2026-11-12T10:00:00Z'])
            ->assertOk()
            ->assertJsonPath('data.status', 'processed');

        $this->billing()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.current_period_end', '2026-11-12T10:00:00+00:00')
            ->assertJsonPath('data.subscription.history.1.from_status', 'pending')
            ->assertJsonPath('data.subscription.history.1.to_status', 'active')
            ->assertJsonPath('data.subscription.history.1.source', 'provider')
            ->assertJsonPath('data.subscription.transactions.0.status', 'succeeded')
            ->assertJsonPath('data.subscription.transactions.0.amount', '10.00')
            ->assertJsonPath('data.subscription.transactions.0.is_simulated', true);
    }

    public function test_repeated_webhook_is_processed_only_once(): void
    {
        $this->subscribe();
        $eventId = 'evt_'.Str::random(10);

        $this->webhook('payment_succeeded', id: $eventId, payment: ['amount' => '10.00'])->assertJsonPath('data.status', 'processed');
        $this->webhook('payment_succeeded', id: $eventId, payment: ['amount' => '10.00'])->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->webhook('payment_succeeded', id: $eventId, payment: ['amount' => '10.00'])->assertJsonPath('data.status', 'duplicate');

        $this->billing()
            ->assertJsonCount(2, 'data.subscription.history')
            ->assertJsonCount(1, 'data.subscription.transactions');
        $this->assertSame(1, (int) DB::scalar('select count(*) from billing.payment_events where external_event_id = ?', [$eventId]));
    }

    public function test_webhook_without_valid_signature_is_rejected_and_not_stored(): void
    {
        $this->subscribe();
        $body = json_encode(['id' => 'evt_forjado', 'type' => 'payment_succeeded', 'subscription_ref' => $this->providerRef()]);

        $this->call('POST', '/api/v1/billing/webhooks/simulated', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_N1ROTA_TIMESTAMP' => (string) now()->getTimestamp(),
            'HTTP_X_N1ROTA_SIGNATURE' => hash_hmac('sha256', now()->getTimestamp().'.'.$body, 'segredo-errado'),
        ], content: $body)->assertUnauthorized()->assertJsonPath('error.code', 'invalid_signature');

        $this->call('POST', '/api/v1/billing/webhooks/simulated', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body)
            ->assertUnauthorized();

        $this->assertSame(0, (int) DB::scalar('select count(*) from billing.payment_events'));
        $this->billing()->assertJsonPath('data.subscription.status', 'pending');
    }

    public function test_replayed_or_tampered_timestamps_are_rejected(): void
    {
        $this->subscribe();
        $body = json_encode(['id' => 'evt_replay', 'type' => 'payment_succeeded', 'subscription_ref' => $this->providerRef(), 'payment' => ['reference' => 'pay_r', 'amount' => '10.00', 'currency' => 'BRL']]);
        $send = fn (int $timestamp, int $signedTimestamp) => $this->call('POST', '/api/v1/billing/webhooks/simulated', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_N1ROTA_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_N1ROTA_SIGNATURE' => hash_hmac('sha256', $signedTimestamp.'.'.$body, self::SECRET),
        ], content: $body);
        $now = now()->getTimestamp();

        // Mensagem legítima capturada e reenviada 6 minutos depois.
        $send($now - 360, $now - 360)->assertUnauthorized();
        // Carimbo trocado para "agora" sem refazer a assinatura.
        $send($now, $now - 360)->assertUnauthorized();
        // Carimbo no futuro além da tolerância.
        $send($now + 600, $now + 600)->assertUnauthorized();

        $this->assertSame(0, (int) DB::scalar('select count(*) from billing.payment_events'));
        $send($now, $now)->assertOk()->assertJsonPath('data.status', 'processed');
        // A mesma entrega repetida dentro da janela não é reprocessada.
        $send($now, $now)->assertOk()->assertJsonPath('data.status', 'duplicate');
    }

    public function test_unknown_provider_has_no_webhook_endpoint(): void
    {
        $this->postJson('/api/v1/billing/webhooks/gateway_real', [])->assertNotFound();
    }

    public function test_failure_then_recovery_and_out_of_order_or_invalid_events_do_not_regress_state(): void
    {
        $this->subscribe();

        $this->webhook('payment_succeeded', occurredAt: '2026-10-12T10:00:00Z', payment: ['amount' => '10.00']);
        $this->webhook('payment_failed', occurredAt: '2026-11-12T10:00:00Z', payment: ['amount' => '10.00', 'failure_reason' => 'Cartão recusado']);
        $this->billing()->assertJsonPath('data.subscription.status', 'past_due');

        // Evento antigo entregue atrasado: registrado, mas o estado não volta.
        $this->webhook('payment_succeeded', occurredAt: '2026-10-20T10:00:00Z', payment: ['amount' => '10.00'])
            ->assertJsonPath('data.status', 'ignored');
        $this->billing()->assertJsonPath('data.subscription.status', 'past_due');

        $this->webhook('payment_succeeded', occurredAt: '2026-11-13T10:00:00Z', payment: ['amount' => '10.00']);
        $this->webhook('subscription_canceled', occurredAt: '2026-11-20T10:00:00Z');
        $this->billing()->assertJsonPath('data.subscription.status', 'canceled');

        // Encerrada é terminal.
        $this->webhook('payment_succeeded', occurredAt: '2026-11-21T10:00:00Z', payment: ['amount' => '10.00'])
            ->assertJsonPath('data.status', 'ignored');

        $statuses = array_column($this->billing()->json('data.subscription.history'), 'to_status');
        $this->assertSame(['pending', 'active', 'past_due', 'active', 'canceled'], $statuses);
        $this->billing()->assertJsonPath('data.subscription.transactions.0.failure_reason', null);
    }

    public function test_failure_before_first_payment_keeps_subscription_pending(): void
    {
        $this->subscribe();

        $this->webhook('payment_failed', payment: ['amount' => '10.00', 'failure_reason' => 'Recusado'])->assertJsonPath('data.status', 'processed');

        $this->billing()
            ->assertJsonPath('data.subscription.status', 'pending')
            ->assertJsonPath('data.subscription.transactions.0.status', 'failed');
    }

    public function test_event_for_unknown_subscription_is_ignored(): void
    {
        $this->webhook('payment_succeeded', ref: 'sim_sub_inexistente', payment: ['amount' => '10.00'])
            ->assertOk()
            ->assertJsonPath('data.status', 'ignored');
    }

    public function test_another_tenant_never_sees_the_subscription(): void
    {
        $this->subscribe();
        $this->webhook('payment_succeeded', payment: ['amount' => '10.00']);

        $other = $this->registerDriver();
        $this->actingAsDriver($other)->getJson('/api/v1/billing/subscription')
            ->assertOk()
            ->assertJsonPath('data.subscription', null);

        // No banco, sob o tenant do outro motorista, nenhuma linha de billing aparece.
        $this->asTenantOf($other, function (): void {
            foreach (['billing.subscriptions', 'billing.subscription_events', 'billing.payment_transactions'] as $table) {
                $this->assertSame(0, (int) DB::scalar("select count(*) from {$table}"), $table);
            }
        });
    }

    public function test_runtime_cannot_read_raw_payloads_or_rewrite_history(): void
    {
        $this->subscribe();
        $this->webhook('payment_succeeded', payment: ['amount' => '10.00']);

        foreach ([
            'select payload from billing.payment_events',
            'update billing.subscription_events set reason = null',
            'delete from billing.subscription_events',
            "insert into billing.plans (id, code, name, price_amount, billing_interval) values (gen_random_uuid(), 'x', 'x', 0, 'month')",
        ] as $statement) {
            try {
                $this->asTenantOf($this->driver, fn () => DB::statement($statement));
                $this->fail("A role de runtime executou: {$statement}");
            } catch (QueryException $exception) {
                $this->assertStringContainsString('permission denied', $exception->getMessage());
            }
        }
    }

    public function test_when_enforced_inactive_tenant_keeps_read_export_correction_and_deletion(): void
    {
        config(['n1rota.billing.enforce' => true]);
        $profile = $this->profileOf($this->driver);
        $earnings = "/api/v1/profiles/{$profile->id}/earnings";

        $this->billing()->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.access.reason', 'no_subscription');

        $this->actingAsDriver($this->driver)->postJson($earnings, $this->earning())
            ->assertStatus(402)
            ->assertJsonPath('error.code', 'subscription_inactive');
        $this->actingAsDriver($this->driver)->getJson($earnings)->assertOk();
        $this->actingAsDriver($this->driver)->get("/api/v1/profiles/{$profile->id}/reports/monthly.csv?month=2026-10")->assertOk();
        $this->actingAsDriver($this->driver)->putJson('/api/v1/account', [
            'name' => 'Nome Corrigido', 'city' => 'Recife', 'platforms' => ['uber'], 'timezone' => 'America/Recife',
        ])->assertOk();

        // Assinatura ativa libera a gravação; fim da vigência volta à leitura.
        $this->subscribe()->assertCreated();
        $this->webhook('payment_succeeded', payment: ['amount' => '10.00'], period: [now()->subDay()->toIso8601String(), now()->addMonth()->toIso8601String()]);
        $created = $this->actingAsDriver($this->driver)->postJson($earnings, $this->earning())->assertCreated();

        // Vencida e não paga: 7 dias de tolerância (a partir do dia seguinte, Brasília) com acesso completo.
        $this->travel(32)->days();
        $this->billing()->assertJsonPath('data.access.level', 'full')->assertJsonPath('data.access.reason', 'grace_period');
        $this->actingAsDriver($this->driver)->postJson($earnings, $this->earning())->assertCreated();

        // Depois: suspensão parcial — consulta e exportação liberadas; escrita (inclusive exclusão) bloqueada.
        $this->travel(8)->days();
        $this->billing()->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.access.reason', 'payment_overdue');
        $this->actingAsDriver($this->driver)->postJson($earnings, $this->earning())->assertStatus(402);
        $this->actingAsDriver($this->driver)->deleteJson("{$earnings}/{$created->json('data.id')}")->assertStatus(402);
        $this->actingAsDriver($this->driver)->getJson($earnings)->assertOk();
        $this->actingAsDriver($this->driver)->get("/api/v1/profiles/{$profile->id}/reports/monthly.csv?month=2026-10")->assertOk();
    }

    public function test_simulation_command_sends_a_signed_event_with_plan_values(): void
    {
        $this->subscribe();
        $email = $this->driver->email;

        $this->artisan('n1rota:billing:simulate', ['email' => $email, 'type' => 'payment_succeeded'])->assertSuccessful();

        $this->billing()
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.transactions.0.amount', '10.00')
            ->assertJsonPath('data.subscription.transactions.0.is_simulated', true);
        $this->assertNotNull($this->billing()->json('data.subscription.current_period_end'));

        $this->artisan('n1rota:billing:simulate', ['email' => 'ninguem@example.com', 'type' => 'payment_succeeded'])->assertFailed();
    }

    public function test_only_the_configured_provider_is_resolved_and_receives_webhooks(): void
    {
        $registry = app(GatewayRegistry::class);

        $this->assertSame('simulated', $registry->current()?->name());
        $this->assertNull($registry->forProvider('asaas'));
        $this->subscribe()->assertJsonPath('data.checkout_url', null);

        // Provedor desligado: o webhook dele deixa de existir.
        config(['n1rota.billing.gateway' => null]);
        $this->assertNull($registry->forProvider('simulated'));
        $this->postJson('/api/v1/billing/webhooks/simulated', [])->assertNotFound();
    }

    public function test_simulated_gateway_refuses_to_exist_in_production(): void
    {
        $this->expectException(LogicException::class);

        new SimulatedGateway(self::SECRET, 'production');
    }

    private function billing(): TestResponse
    {
        return $this->actingAsDriver($this->driver)->getJson('/api/v1/billing/subscription');
    }

    private function subscribe(string $plan = 'teste-mensal'): TestResponse
    {
        return $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => $plan, 'accept_terms' => true]);
    }

    private function providerRef(): string
    {
        return $this->asTenantOf($this->driver, fn () => (string) DB::scalar('select provider_subscription_ref from billing.subscriptions'));
    }

    /**
     * @param  array<string, string>|null  $payment
     * @param  array{0: string, 1: string}|null  $period
     */
    private function webhook(
        string $type,
        ?string $id = null,
        ?string $occurredAt = null,
        ?array $payment = null,
        ?array $period = null,
        ?string $ref = null,
    ): TestResponse {
        $payload = [
            'id' => $id ?? 'evt_'.Str::random(12),
            'type' => $type,
            'subscription_ref' => $ref ?? $this->providerRef(),
            'occurred_at' => $occurredAt ?? now()->toIso8601String(),
        ];

        if ($payment !== null) {
            $payload['payment'] = ['reference' => 'pay_'.Str::random(10), 'currency' => 'BRL', ...$payment];
        }

        if ($period !== null) {
            $payload['period'] = ['start' => $period[0], 'end' => $period[1]];
        }

        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/billing/webhooks/simulated', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_N1ROTA_TIMESTAMP' => (string) now()->getTimestamp(),
            'HTTP_X_N1ROTA_SIGNATURE' => hash_hmac('sha256', now()->getTimestamp().'.'.$body, self::SECRET),
        ], content: $body);
    }

    /** @return array<string, string> */
    private function earning(): array
    {
        return ['work_date' => '2026-10-10', 'platform' => 'uber', 'shift' => 'morning', 'amount' => '100.00', 'amount_basis' => 'net'];
    }

    /**
     * Planos são dados administrativos: a role de runtime só os lê. Gravados
     * pela identidade de migrations (fora da transação do teste, idempotente).
     */
    private function ensurePlan(string $code, string $price, string $interval, string $status): void
    {
        DB::connection(config('n1rota.database.migrations_connection'))->statement(
            "insert into billing.plans (id, code, name, price_amount, currency, billing_interval, status, created_at, updated_at)
             values (gen_random_uuid(), ?, ?, ?, 'BRL', ?, ?, now(), now()) on conflict (code) do nothing",
            [$code, 'Plano '.$code, $price, $interval, $status],
        );
    }
}
