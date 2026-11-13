<?php

namespace Tests\Feature\Central;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Central\CentralDispatcher;
use App\Domain\Central\CentralOutbox;
use App\Domain\Identity\Models\User;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Integração com a Nissitech Central (v6.3): o billing publica assinatura, cobrança e pagamento
 * na outbox na mesma transação; o despacho é assinado, repetível e não afeta o produto quando a
 * Central falha; o suporte do titular nasce no N1Rota (RLS) e o retorno da equipe volta ao mesmo
 * protocolo, autenticado, deduplicado e sem regredir o andamento.
 */
final class CentralIntegrationTest extends TestCase
{
    use RefreshTestDatabase;

    private const WEBHOOK = 'segredo-de-teste-do-webhook';

    private const SECRET = 'whsec_teste_da_integracao_com_a_central';

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.billing.simulated_webhook_secret' => self::WEBHOOK, 'n1rota.billing.enforce' => false,
            'n1rota.central.url' => 'https://central.exemplo', 'n1rota.central.key_id' => 'pk_n1rota_sandbox_teste', 'n1rota.central.secret' => self::SECRET,
            'n1rota.central.environment' => 'sandbox',
        ]);
        // Plano criado na transação do teste (desfeito ao final): não deixa estado para outras classes.
        $this->activeTestPlan('central-teste', '10.00');
        $this->driver = $this->registerDriver();
    }

    /** @return list<object> */
    private function outbox(): array
    {
        return DB::table('integration.central_outbox')->orderBy('id')->get()->all();
    }

    private function providerWebhook(string $type, array $payment): TestResponse
    {
        $ref = $this->asTenantOf($this->driver, fn () => (string) DB::scalar('select provider_subscription_ref from billing.subscriptions'));
        $body = json_encode(['id' => 'evt_'.Str::random(12), 'type' => $type, 'subscription_ref' => $ref, 'occurred_at' => now()->toIso8601String(),
            'payment' => ['reference' => 'pay_ref_1', 'currency' => 'BRL', ...$payment]], JSON_THROW_ON_ERROR);

        return $this->call('POST', '/api/v1/billing/webhooks/simulated', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_N1ROTA_TIMESTAMP' => (string) now()->getTimestamp(),
            'HTTP_X_N1ROTA_SIGNATURE' => hash_hmac('sha256', now()->getTimestamp().'.'.$body, self::WEBHOOK),
        ], content: $body);
    }

    private function centralUpdate(array $payload, ?string $secret = null): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $ts = (string) now()->getTimestamp();

        return $this->call('POST', '/api/v1/integrations/central/support-updates', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_NISSITECH_KEY_ID' => 'pk_n1rota_sandbox_teste', 'HTTP_X_NISSITECH_TIMESTAMP' => $ts,
            'HTTP_X_NISSITECH_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret ?? self::SECRET),
        ], content: $body);
    }

    public function test_billing_publica_assinatura_cobranca_e_pagamento_na_mesma_transacao(): void
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'central-teste', 'accept_terms' => true])->assertCreated();
        $this->assertSame(['subscription.started'], array_column($this->outbox(), 'event_type'));
        $started = json_decode($this->outbox()[0]->payload, true);
        $this->assertSame(['10.00', 'BRL', 'monthly', 'pending', 'central-teste'], [$started['amount'], $started['currency'], $started['interval'], $started['status'], $started['plan']['code']]);
        $this->assertSame($this->tenantOf($this->driver)->getKey(), $started['customer']['id']);

        $this->providerWebhook('payment_succeeded', ['amount' => '10.00'])->assertOk();
        $types = array_column($this->outbox(), 'event_type');
        $this->assertSame(['subscription.started', 'charge.created', 'payment.confirmed', 'subscription.updated'], $types);
        $byType = collect($this->outbox())->keyBy('event_type');
        $pay = json_decode($byType['payment.confirmed']->payload, true);
        $this->assertSame(['10.00', 'simulated', 'pay_ref_1'], [$pay['gross'], $pay['provider']['key'], $pay['provider']['payment_id']]);
        $this->assertArrayNotHasKey('fee', $pay, 'o N1Rota não conhece a taxa do provedor: não envia zero');
        $this->assertSame([1, 2], [(int) $byType['subscription.started']->aggregate_version, (int) $byType['subscription.updated']->aggregate_version], 'versão crescente por registro');
        $this->assertSame('paid', json_decode($byType['charge.created']->payload, true)['status']);

        // Rollback do fato de negócio desfaz o evento junto.
        $before = count($this->outbox());
        try {
            DB::transaction(function () {
                $this->asTenantOf($this->driver, fn () => DB::table('billing.subscriptions')->update(['status' => 'active']));
                app(CentralOutbox::class)->record('subscription.updated', 'subscription', 'x', ['a' => 1]);
                throw new \RuntimeException('falha depois do evento');
            });
        } catch (\RuntimeException) {
        }
        $this->assertCount($before, $this->outbox());
    }

    public function test_despacho_assinado_repetivel_e_central_indisponivel_nao_afeta_o_produto(): void
    {
        config(['n1rota.central.url' => '']);
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'central-teste', 'accept_terms' => true])->assertCreated();
        $this->assertNotNull(app(CentralDispatcher::class)->dispatch()['skipped'], 'sem configuração: acumula');
        $this->assertSame('pending', $this->outbox()[0]->status);

        config(['n1rota.central.url' => 'https://central.exemplo']);
        $responses = [Http::response('', 503), Http::response(['status' => 'accepted', 'processing_status' => 'processed'], 202)];
        $seen = [];
        Http::fake(function (HttpRequest $request) use (&$responses, &$seen) {
            $seen[] = $request;

            return array_shift($responses);
        });
        $this->assertSame(1, app(CentralDispatcher::class)->dispatch()['retry'], 'Central fora do ar: nova tentativa, produto intacto');
        $row = $this->outbox()[0];
        $this->assertSame(['pending', 1, 503], [$row->status, (int) $row->attempts, (int) $row->last_http_status]);
        DB::table('integration.central_outbox')->update(['next_attempt_at' => now()->subMinute()]);
        $this->travel(2)->seconds();
        $this->assertSame(1, app(CentralDispatcher::class)->dispatch()['delivered']);
        $this->assertSame('delivered', $this->outbox()[0]->status);
        // Reenvio: mesmo event_id e mesmo corpo; assinatura sobre "timestamp.corpo" com o segredo da integração.
        [$first, $second] = $seen;
        $this->assertSame($first->body(), $second->body());
        $this->assertSame('https://central.exemplo/api/v1/integrations/products/n1rota/events', $second->url());
        $ts = $second->header('X-Nissitech-Timestamp')[0];
        $this->assertSame('sha256='.hash_hmac('sha256', $ts.'.'.$second->body(), self::SECRET), $second->header('X-Nissitech-Signature')[0]);
        $envelope = json_decode($second->body(), true);
        $this->assertSame(['n1rota', 'sandbox', 'subscription', 1, '2026-11-v1'], [$envelope['product_id'], $envelope['environment'], $envelope['aggregate_type'], $envelope['aggregate_version'], $envelope['schema_version']]);

        // 409 (mesmo id, outro corpo na Central) fica como falha visível, sem repetir.
        $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets', ['kind' => 'question', 'subject' => 'Dúvida', 'message' => 'Como exporto?'])->assertCreated();
        Http::fake(fn () => Http::response(['error' => ['code' => 'event_conflict']], 409));
        $this->assertSame(1, app(CentralDispatcher::class)->dispatch()['failed']);
        $this->assertSame(['failed' => 1, 'delivered' => 1], array_intersect_key(app(CentralDispatcher::class)->health(), ['failed' => 0, 'delivered' => 0]));
    }

    public function test_suporte_nasce_no_produto_isolado_por_titular_e_recebe_o_retorno_da_equipe(): void
    {
        $ticket = $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets', ['kind' => 'bug', 'subject' => 'Relatório não fecha', 'message' => 'O total diverge.', 'origin_reference' => '/relatorios'])
            ->assertCreated()->assertJsonPath('data.status', 'open')->assertJsonPath('data.team_status', 'open')->json('data');
        $this->assertMatchesRegularExpression('/^N1R-\d{6}-[A-Z0-9]{6}$/', $ticket['protocol']);
        $created = collect($this->outbox())->firstWhere('event_type', 'support.created');
        $this->assertSame([$ticket['protocol'], 'bug', '/relatorios', 'O total diverge.'], [json_decode($created->payload, true)['protocol'], json_decode($created->payload, true)['kind'], json_decode($created->payload, true)['origin_reference'], json_decode($created->payload, true)['message']['body']]);

        // Outro titular não vê o protocolo (RLS + escopo).
        $other = $this->registerDriver(email: 'outro@exemplo.com.br');
        $this->actingAsDriver($other)->getJson('/api/v1/support/tickets/'.$ticket['id'])->assertNotFound();
        $this->assertSame([], $this->actingAsDriver($other)->getJson('/api/v1/support/tickets')->json('data'));

        // Retorno da equipe pela Central: autenticado, aplicado, deduplicado; versão antiga não regride.
        $update = ['update_id' => (string) Str::uuid(), 'type' => 'message', 'protocol' => $ticket['protocol'], 'version' => 2, 'status' => 'in_progress',
            'message' => ['id' => (string) Str::uuid(), 'author' => 'team', 'author_name' => 'Ana', 'body' => 'Estamos verificando.', 'sent_at' => now()->toIso8601String()]];
        $this->centralUpdate($update, 'segredo-errado')->assertStatus(401);
        $this->centralUpdate($update)->assertOk()->assertJsonPath('status', 'applied');
        $this->centralUpdate($update)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->centralUpdate(['version' => 3] + $update)->assertStatus(409);
        $this->centralUpdate(['update_id' => (string) Str::uuid(), 'type' => 'status', 'protocol' => $ticket['protocol'], 'version' => 1, 'status' => 'open'])->assertJsonPath('status', 'stale');
        $this->centralUpdate(['update_id' => (string) Str::uuid(), 'type' => 'status', 'protocol' => 'N1R-000000-XXXXXX', 'version' => 9, 'status' => 'open'])->assertNotFound();

        $detail = $this->actingAsDriver($this->driver)->getJson('/api/v1/support/tickets/'.$ticket['id'])->assertOk()->json('data');
        $this->assertSame('in_progress', $detail['team_status']);
        $this->assertSame([['customer', null, 'O total diverge.'], ['team', 'Ana', 'Estamos verificando.']], array_map(fn ($m) => [$m['author'], $m['author_name'], $m['body']], $detail['messages']));

        // Titular responde e encerra: eventos na outbox, mesmo protocolo.
        $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets/'.$ticket['id'].'/messages', ['message' => 'Obrigado, aguardo.'])->assertCreated();
        $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets/'.$ticket['id'].'/close')->assertOk()->assertJsonPath('data.status', 'closed');
        $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets/'.$ticket['id'].'/messages', ['message' => 'Mais uma coisa'])->assertStatus(422);
        $this->assertSame(['support.created', 'support.message_added', 'support.status_changed'], collect($this->outbox())->whereIn('aggregate_type', ['support'])->pluck('event_type')->all());
        $this->assertSame([1, 2, 3], collect($this->outbox())->where('aggregate_type', 'support')->pluck('aggregate_version')->map(fn ($v) => (int) $v)->all());

        // Pedido de contato entra na mesma fila (kind = contact).
        $this->actingAsDriver($this->driver)->postJson('/api/v1/support/contact-requests', ['channel' => 'whatsapp', 'value' => '51999990000', 'subject' => 'Plano anual', 'message' => 'Liguem à tarde.'])->assertCreated()->assertJsonPath('data.kind', 'contact');
        $this->assertSame('contact.requested', collect($this->outbox())->last()->event_type);
    }

    public function test_painel_nissitech_consulta_protocolos_de_todos_os_titulares_e_navega_para_a_central(): void
    {
        config(['n1rota.central.admin_url' => 'https://central.exemplo']);
        $a = $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets', ['kind' => 'bug', 'subject' => 'Erro A', 'message' => 'Detalhe A'])->assertCreated()->json('data.protocol');
        $other = $this->registerDriver(email: 'b@exemplo.com.br');
        $this->actingAsDriver($other)->postJson('/api/v1/support/tickets', ['kind' => 'question', 'subject' => 'Dúvida B', 'message' => 'Detalhe B'])->assertCreated();
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();

        $admin = AdminUser::create(['name' => 'Vera', 'email' => 'vera@nissitech.test', 'password' => 'SenhaDoPainel2026!', 'role' => AdminRole::Viewer]);
        $this->fromSpa()->getJson('/api/v1/admin/support')->assertUnauthorized();
        $list = $this->fromSpa()->actingAs($admin, 'admin')->getJson('/api/v1/admin/support')->assertOk()->json();
        $this->assertSame([1, 1, 2], [$list['meta']['current_page'], $list['meta']['last_page'], $list['meta']['total']]);
        $detail = $this->fromSpa()->actingAs($admin, 'admin')->getJson('/api/v1/admin/support/'.$a)->assertOk()->json('data');
        $this->assertSame(['Detalhe A'], array_column($detail['messages'], 'body'));
        $this->assertSame('https://central.exemplo/painel/produtos?protocolo='.$a, $detail['central_url'], 'atendimento na Central (fila única)');
        $this->fromSpa()->actingAs($admin, 'admin')->postJson('/api/v1/admin/support/'.$a)->assertStatus(405);
    }
}
