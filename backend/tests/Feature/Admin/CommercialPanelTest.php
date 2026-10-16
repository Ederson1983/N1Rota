<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Gestão comercial no painel: visão geral, assinaturas, financeiro SaaS,
 * planos e observações — com menor privilégio, auditoria, máquina de
 * estados do billing e sem tocar os lançamentos dos motoristas.
 */
final class CommercialPanelTest extends TestCase
{
    use RefreshTestDatabase;

    private const PASSWORD = 'senhaDoPainel2026!';

    private AdminUser $viewer;

    private AdminUser $manager;

    private AdminUser $owner;

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'n1rota.billing.gateway' => SimulatedGateway::NAME,
            'n1rota.billing.simulated_webhook_secret' => 'segredo-de-teste-do-webhook',
        ]);
        $this->activeTestPlan('painel-mensal', '30.00');

        $this->viewer = AdminUser::create(['name' => 'Vera', 'email' => 'vera@nissitech.test', 'password' => self::PASSWORD, 'role' => AdminRole::Viewer]);
        $this->manager = AdminUser::create(['name' => 'Mário', 'email' => 'mario@nissitech.test', 'password' => self::PASSWORD, 'role' => AdminRole::Manager]);
        $this->owner = AdminUser::create(['name' => 'Olga', 'email' => 'olga@nissitech.test', 'password' => self::PASSWORD, 'role' => AdminRole::Owner]);
        $this->driver = $this->registerDriver(email: 'ana.motorista@example.com');
    }

    public function test_overview_with_empty_database_has_no_rates_and_no_errors(): void
    {
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.mrr.current', '0.00')
            ->assertJsonPath('data.churn.customer_rate', null)
            ->assertJsonPath('data.conversion.rate', null)
            ->assertJsonPath('data.revenue.received.amount', '0.00')
            ->assertJsonCount(12, 'data.mrr.evolution');
    }

    public function test_overview_counts_simulated_mrr_separately_from_real(): void
    {
        $this->activeSubscription();

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/overview?simulados=1')
            ->assertOk()
            ->assertJsonPath('data.mrr.current', '30.00')
            ->assertJsonPath('data.customers.subscribers_by_status.active', 1)
            ->assertJsonPath('data.customers.new_subscribers', 1)
            ->assertJsonPath('data.revenue.received.amount', '30.00');

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/overview')
            ->assertJsonPath('data.mrr.current', '0.00')
            ->assertJsonPath('data.customers.subscribers_by_status.active', 0);

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/overview?de=2026-13-01')->assertUnprocessable();
    }

    public function test_subscriptions_list_and_detail_show_commercial_data_only(): void
    {
        $id = $this->activeSubscription();

        $list = $this->asAdmin($this->viewer)->getJson('/api/v1/admin/subscriptions?status=active&simulados=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.customer.email', 'ana.motorista@example.com')
            ->assertJsonPath('data.0.plan.code', 'painel-mensal')
            ->assertJsonPath('data.0.is_simulated', true);
        $this->assertArrayNotHasKey('earnings', $list->json('data.0'));

        $this->asAdmin($this->viewer)->getJson("/api/v1/admin/subscriptions/{$id}")
            ->assertOk()
            ->assertJsonPath('data.transactions.0.status', 'succeeded')
            ->assertJsonPath('data.history.0.to_status', 'active')
            ->assertJsonPath('data.webhooks.0.status', 'processed');
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/subscriptions/00000000-0000-0000-0000-000000000000')->assertNotFound();
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/subscriptions/nao-e-uuid')->assertNotFound();
    }

    public function test_viewer_cannot_change_subscriptions_plans_or_write_notes(): void
    {
        $id = $this->activeSubscription();

        $this->asAdmin($this->viewer)->postJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['mode' => 'period_end', 'reason' => 'Pedido do cliente'])->assertForbidden();
        $this->asAdmin($this->viewer)->postJson("/api/v1/admin/subscriptions/{$id}/simulate", ['event' => 'payment_failed'])->assertForbidden();
        $this->asAdmin($this->viewer)->postJson('/api/v1/admin/notes', ['target_type' => 'subscription', 'target_id' => $id, 'body' => 'Teste'])->assertForbidden();
        $this->asAdmin($this->viewer)->postJson('/api/v1/admin/plans', $this->newPlan())->assertForbidden();
        // Gestor não gerencia planos (só o proprietário).
        $this->asAdmin($this->manager)->postJson('/api/v1/admin/plans', $this->newPlan())->assertForbidden();

        $this->assertSame('active', $this->subscription()->status->value);
    }

    public function test_driver_session_never_reaches_admin_commercial_endpoints(): void
    {
        $id = $this->activeSubscription();

        foreach (['/api/v1/admin/overview', '/api/v1/admin/finance', '/api/v1/admin/subscriptions', "/api/v1/admin/subscriptions/{$id}", '/api/v1/admin/plans', '/api/v1/admin/settings'] as $url) {
            $this->actingAsDriver($this->driver)->getJson($url)->assertUnauthorized();
        }
        $this->actingAsDriver($this->driver)->postJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['mode' => 'immediate', 'reason' => 'tentativa'])->assertUnauthorized();
    }

    public function test_manager_cancels_through_the_state_machine_with_audit(): void
    {
        $id = $this->activeSubscription();

        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['mode' => 'period_end', 'reason' => 'x'])->assertUnprocessable();
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['mode' => 'period_end', 'reason' => 'Pedido do cliente por telefone'])
            ->assertOk()
            ->assertJsonPath('data.outcome', 'scheduled')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.cancel_source', 'admin');

        $this->asAdmin($this->manager)->deleteJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['reason' => 'Cliente desistiu do cancelamento'])
            ->assertOk()
            ->assertJsonPath('data.cancel_at', null);

        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['mode' => 'immediate', 'reason' => 'Fraude confirmada no cartão'])
            ->assertOk()
            ->assertJsonPath('data.status', 'canceled');
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/cancellation", ['mode' => 'immediate', 'reason' => 'Repetido de novo'])->assertConflict();

        $this->assertSame(
            ['admin.subscription_cancel_requested', 'admin.subscription_cancel_revoked', 'admin.subscription_cancel_requested'],
            DB::table('core.admin_audit_log')->where('target_id', $id)->where('action', 'like', 'admin.subscription_cancel%')->orderBy('created_at')->orderBy('id')->pluck('action')->all(),
        );
        $sources = $this->asTenantOf($this->driver, fn () => DB::table('billing.subscription_events')->where('source', 'admin')->count());
        $this->assertSame(3, $sources);
    }

    public function test_simulated_scenarios_follow_webhook_idempotency_and_never_touch_real_subscriptions(): void
    {
        $id = $this->activeSubscription();

        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/simulate", ['event' => 'payment_failed'])
            ->assertOk()->assertJsonPath('data.status', 'past_due');
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/simulate", ['event' => 'payment_succeeded'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/simulate", ['event' => 'duplicate_webhook'])
            ->assertOk()->assertJsonPath('data.outcomes', ['processed', 'duplicate']);
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/simulate", ['event' => 'payment_refunded'])->assertOk();
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/reconcile")
            ->assertOk()->assertJsonPath('data.reconciliation.actions', []);

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/finance?simulados=1')
            ->assertOk()
            ->assertJsonPath('data.summary.refunded.count', 1)
            ->assertJsonPath('data.summary.declined.count', 1)
            ->assertJsonPath('meta.total', 4);
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/finance')->assertJsonPath('meta.total', 0);

        // Sem o provedor simulado (ex.: produção), nenhum cenário é aceito.
        config(['n1rota.billing.gateway' => null]);
        $this->asAdmin($this->manager)->postJson("/api/v1/admin/subscriptions/{$id}/simulate", ['event' => 'payment_failed'])->assertConflict();
    }

    public function test_notes_are_append_only_with_author_and_audit(): void
    {
        $id = $this->activeSubscription();

        $this->asAdmin($this->manager)->postJson('/api/v1/admin/notes', ['target_type' => 'subscription', 'target_id' => $id, 'body' => 'Cliente pediu boleto.'])
            ->assertCreated()->assertJsonPath('data.author', 'Mário');
        $this->asAdmin($this->manager)->postJson('/api/v1/admin/notes', ['target_type' => 'account', 'target_id' => '00000000-0000-0000-0000-000000000000', 'body' => 'Inexistente'])
            ->assertNotFound();
        $this->asAdmin($this->viewer)->getJson("/api/v1/admin/notes?target_type=subscription&target_id={$id}")
            ->assertOk()->assertJsonPath('data.0.body', 'Cliente pediu boleto.');

        $this->assertSame(1, DB::table('core.admin_audit_log')->where('action', 'admin.note_added')->count());
        $this->assertStringNotContainsString('boleto', (string) DB::table('core.admin_audit_log')->where('action', 'admin.note_added')->value('details'));

        try {
            DB::statement('delete from core.admin_notes');
            $this->fail('A role de runtime apagou observações.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('permission denied', $exception->getMessage());
        }
    }

    public function test_owner_manages_plans_without_retroactive_price_changes(): void
    {
        $created = $this->asAdmin($this->owner)->postJson('/api/v1/admin/plans', $this->newPlan())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft');
        $planId = $created->json('data.id');

        $this->asAdmin($this->owner)->putJson("/api/v1/admin/plans/{$planId}", ['name' => 'Mensal', 'price_amount' => '45.00'])
            ->assertOk()->assertJsonPath('data.price_amount', '45.00');
        $this->asAdmin($this->owner)->putJson("/api/v1/admin/plans/{$planId}/status", ['status' => 'active', 'confirm_price' => '40.00'])
            ->assertUnprocessable();
        $this->asAdmin($this->owner)->putJson("/api/v1/admin/plans/{$planId}/status", ['status' => 'active', 'confirm_price' => '45,00'])
            ->assertOk()->assertJsonPath('data.status', 'active');
        // Publicado: o preço não muda mais (cria-se outro plano).
        $this->asAdmin($this->owner)->putJson("/api/v1/admin/plans/{$planId}", ['name' => 'Mensal', 'price_amount' => '50.00'])
            ->assertConflict();
        $this->asAdmin($this->owner)->putJson("/api/v1/admin/plans/{$planId}/status", ['status' => 'draft'])->assertConflict();

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/plans')
            ->assertOk()
            ->assertJsonPath('meta.test_plans_allowed', true);
        $this->assertSame(3, DB::table('core.admin_audit_log')->where('action', 'like', 'admin.plan_%')->count());
    }

    public function test_outside_development_paid_plans_stay_unpublished_without_a_real_provider(): void
    {
        $planId = $this->asAdmin($this->owner)->postJson('/api/v1/admin/plans', $this->newPlan())->assertCreated()->json('data.id');
        // Catálogo de produção (fora de local/testing) sem provedor real configurado.
        config(['n1rota.billing.development_catalog' => false, 'n1rota.billing.gateway' => null]);
        $this->asAdmin($this->owner)->putJson("/api/v1/admin/plans/{$planId}/status", ['status' => 'active', 'confirm_price' => '40.00'])
            ->assertConflict()
            ->assertJsonPath('error.message', 'Publicação bloqueada: o pagamento online real ainda não está configurado neste ambiente.');
        $this->assertSame('draft', DB::table('billing.plans')->where('id', $planId)->value('status'));
    }

    public function test_plan_with_subscriptions_never_changes_price_even_in_draft(): void
    {
        $this->activeSubscription();
        $planId = (string) DB::table('billing.plans')->where('code', 'painel-mensal')->value('id');

        // Mesmo voltando a rascunho pelo banco, o gatilho protege o preço contratado.
        DB::statement("select admin.set_plan_status(?, 'draft')", [$planId]);
        try {
            DB::transaction(fn () => DB::statement('select admin.update_plan(?, ?, null, 99)', [$planId, 'Plano de teste']));
            $this->fail('O preço de um plano com assinaturas foi alterado.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('já tem assinaturas', $exception->getMessage());
        }
        $this->assertSame('30.00', (string) DB::table('billing.plans')->where('id', $planId)->value('price_amount'));
    }

    public function test_customers_list_shows_origin_and_privacy_without_financial_records(): void
    {
        $this->activeSubscription();

        $response = $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?origin=app')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.origin.channel', 'app')
            ->assertJsonPath('data.0.subscription.plan_name', 'Plano painel-mensal');
        $this->assertSame(0, $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts?origin=site')->json('meta.total'));

        $detail = $this->asAdmin($this->viewer)->getJson('/api/v1/admin/accounts/'.$this->driver->id)->assertOk();
        $this->assertSame([], $detail->json('data.privacy_requests'));
        $this->assertStringNotContainsString('earnings', json_encode($response->json()));
    }

    private function activeSubscription(): string
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'painel-mensal', 'accept_terms' => true])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
        $this->assertSame('processed', app(SimulatedProviderEvents::class)->emit($this->subscription(), ProviderEventType::PaymentSucceeded));

        return $this->subscription()->id;
    }

    private function subscription(): Subscription
    {
        return $this->asTenantOf($this->driver, fn () => Subscription::withoutGlobalScope(TenantScope::class)->with('plan')->sole());
    }

    /** @return array<string, mixed> */
    private function newPlan(): array
    {
        return ['code' => 'mensal-2027', 'name' => 'Mensal', 'price_amount' => '40.00', 'billing_interval' => 'month'];
    }

    private function asAdmin(AdminUser $admin): static
    {
        return $this->fromSpa()->actingAs($admin, 'admin');
    }
}
