<?php

namespace Tests\Feature\Central;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Central\CentralDispatcher;
use App\Domain\Central\CentralOutbox;
use App\Domain\Identity\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

    public function test_piloto_carga_unitaria_do_pagamento_existente_reenvio_preservado_e_status(): void
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'central-teste', 'accept_terms' => true])->assertCreated();
        $this->providerWebhook('payment_succeeded', ['amount' => '10.00'])->assertOk();
        $live = json_decode(collect($this->outbox())->firstWhere('event_type', 'payment.confirmed')->payload, true);
        $txId = $this->asTenantOf($this->driver, fn () => (string) DB::scalar('select id from billing.payment_transactions'));
        // A outbox é só de inserção para o runtime (sem DELETE): a carga do pagamento "anterior à
        // integração" é conferida pelos eventos marcados como carga inicial.
        $backfilled = fn () => collect($this->outbox())->filter(fn ($r) => (bool) $r->backfill)->values();

        // Simulação: conta sem gravar e sem --confirm; recorte que não existe não enfileira nada.
        $this->artisan('n1rota:central:backfill', ['--dry-run' => true, '--payment' => [$txId]])
            ->expectsOutputToContain('Simulação (nada gravado): 1 titular(es), 1 assinatura(s), 1 cobrança(s), 1 pagamento(s), 0 reembolso(s)')->assertSuccessful();
        $this->artisan('n1rota:central:backfill', ['--dry-run' => true, '--payment' => [(string) Str::uuid()]])->expectsOutputToContain('Nenhum registro no recorte')->assertSuccessful();
        $this->artisan('n1rota:central:backfill', ['--payment' => [$txId]])->assertFailed();
        $this->assertCount(0, $backfilled());

        // Carga unitária: assinatura, cobrança e pagamento do recorte, marcados como carga inicial, com o corpo do evento ao vivo.
        $this->artisan('n1rota:central:backfill', ['--confirm' => true, '--payment' => [$txId]])->assertSuccessful();
        $rows = $backfilled();
        $this->assertSame(['subscription.updated', 'charge.updated', 'payment.confirmed'], $rows->pluck('event_type')->all());
        $payment = $rows->firstWhere('event_type', 'payment.confirmed');
        $this->assertSame($live, json_decode($payment->payload, true), 'mesma identidade e mesmo corpo do evento ao vivo');

        // Despacho restrito ao evento do piloto; o restante fica na fila.
        $seen = [];
        Http::fake(function (HttpRequest $request) use (&$seen) {
            $seen[] = $request;

            return Http::response(['status' => count($seen) > 1 ? 'duplicate' : 'accepted', 'processing_status' => 'processed'], 202);
        });
        $this->artisan('n1rota:central:dispatch', ['--event' => [$payment->event_id]])->expectsOutputToContain('1 reivindicado(s), 1 entregue(s)')->assertSuccessful();
        $this->assertSame(['pending', 'pending', 'delivered'], $backfilled()->pluck('status')->all());
        $this->assertSame(0, collect($this->outbox())->where('backfill', false)->where('status', 'delivered')->count(), 'eventos fora do recorte continuam na fila');

        // Reenvio autorizado: mesmo event_id e corpo; só timestamp e assinatura mudam.
        $this->artisan('n1rota:central:redeliver', ['event_id' => [$payment->event_id]])->assertFailed();
        $this->artisan('n1rota:central:redeliver', ['event_id' => [$payment->event_id], '--confirm' => true])->assertSuccessful();
        $this->travel(5)->seconds();
        $this->artisan('n1rota:central:dispatch', ['--event' => [$payment->event_id]])->assertSuccessful();
        [$first, $second] = $seen;
        $this->assertSame($first->body(), $second->body());
        $this->assertNotSame($first->header('X-Nissitech-Timestamp')[0], $second->header('X-Nissitech-Timestamp')[0]);
        $this->assertSame(2, (int) DB::table('integration.central_outbox')->where('event_id', $payment->event_id)->value('attempts'));

        // Estado operacional: pendentes, idade do mais antigo e último entregue, sem segredos.
        $status = app(CentralDispatcher::class)->status();
        $this->assertSame([true, count($this->outbox()) - 1, 0, 1, 'payment.confirmed'], [$status['configured'], $status['pending'], $status['failed'], $status['delivered'], $status['last_delivered']['event_type']]);
        $this->assertNotNull($status['oldest_pending_age_seconds']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($status));
        $this->artisan('n1rota:central:status', ['--max-age' => 0])->assertFailed();

        // Cobrança reembolsada entra com o pagamento e o reembolso ligados (mesmo corpo do evento ao vivo).
        $this->providerWebhook('payment_refunded', ['amount' => '10.00'])->assertOk();
        $liveRefund = json_decode(collect($this->outbox())->firstWhere('event_type', 'payment.refunded')->payload, true);
        $this->artisan('n1rota:central:backfill', ['--confirm' => true, '--payment' => [$txId]])->expectsOutputToContain('1 pagamento(s), 1 reembolso(s)')->assertSuccessful();
        $refund = $backfilled()->where('event_type', 'payment.refunded')->values();
        $this->assertCount(1, $refund);
        $this->assertSame($liveRefund, json_decode($refund[0]->payload, true));
    }

    public function test_filtro_vazio_ou_invalido_na_carga_recusa_antes_de_varrer_e_nao_vira_carga_geral(): void
    {
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'central-teste', 'accept_terms' => true])->assertCreated();
        $this->providerWebhook('payment_succeeded', ['amount' => '10.00'])->assertOk();
        $txId = $this->asTenantOf($this->driver, fn () => (string) DB::scalar('select id from billing.payment_transactions'));
        $before = DB::table('integration.central_outbox')->count();
        $tenantScans = 0;
        DB::listen(function ($query) use (&$tenantScans) {
            if (str_contains($query->sql, 'core"."tenants') || str_contains($query->sql, 'core.tenants')) {
                $tenantScans++;
            }
        });

        foreach ([
            ['--payment' => ['']], ['--payment' => [' ']], ['--payment' => [$txId, '']], ['--subscription' => ['']],
            ['--subscription' => ['nao-e-uuid']], ['--payment' => [$txId], '--subscription' => ['']], ['--since' => ''], ['--until' => '  '],
        ] as $filters) {
            $this->artisan('n1rota:central:backfill', ['--confirm' => true] + $filters)->assertFailed();
        }
        $this->assertSame($before, DB::table('integration.central_outbox')->count(), 'nenhum evento gravado');
        $this->assertSame(0, DB::table('integration.central_outbox')->where('backfill', true)->count());
        $this->assertSame(0, $tenantScans, 'a recusa vem antes de varrer titulares');

        // O recorte válido continua funcionando, e a carga geral só sem nenhum filtro.
        $this->artisan('n1rota:central:backfill', ['--confirm' => true, '--payment' => [$txId]])->assertSuccessful();
        $this->assertSame(3, DB::table('integration.central_outbox')->where('backfill', true)->count());
    }

    public function test_envio_agendado_so_existe_depois_da_ativacao_explicita(): void
    {
        $dispatch = fn () => collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'n1rota:central:dispatch'));
        config(['n1rota.central.scheduled_dispatch' => false]);
        $this->assertFalse($dispatch()->filtersPass($this->app), 'credencial configurada não basta: o agendamento espera a ativação');
        config(['n1rota.central.scheduled_dispatch' => true]);
        $this->assertTrue($dispatch()->filtersPass($this->app));
    }

    /**
     * Fechamento do E4 §7: anexos da resposta da equipe. Busca servidor a servidor no endereço
     * configurado (HMAC), validação (tamanho, sha256, tipo real), disco privado, download só do
     * titular, reentrega sem duplicar, Central fora do ar sem perder a mensagem e recuperação.
     */
    public function test_anexos_da_resposta_buscados_validados_e_baixados_so_pelo_titular(): void
    {
        Storage::fake('local');
        // Leitura direta sob o RLS do titular (FORCE ROW LEVEL SECURITY).
        $att = fn () => DB::table('support.attachments');
        $as = fn (callable $q) => $this->asTenantOf($this->driver, $q);
        $ticket = $this->actingAsDriver($this->driver)->postJson('/api/v1/support/tickets', ['kind' => 'question', 'subject' => 'Como exporto?', 'message' => 'Preciso do passo a passo.'])->assertCreated()->json('data');
        $pdf = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
        $txt = "1. abra a rota\n2. recalcule\n";
        $ref = fn (string $id, string $name, string $type, string $content) => ['id' => $id, 'name' => $name, 'content_type' => $type, 'size' => strlen($content), 'sha256' => hash('sha256', $content),
            'fetch_path' => '/api/v1/integrations/products/n1rota/support/attachments'];
        [$pdfId, $txtId, $badId] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $down = true;
        Http::fake(function (HttpRequest $r) use (&$down, $pdfId, $txtId, $badId, $pdf, $txt) {
            $this->assertSame('https://central.exemplo/api/v1/integrations/products/n1rota/support/attachments', $r->url(), 'só o endereço configurado da Central');
            $this->assertSame('sha256='.hash_hmac('sha256', $r->header('X-Nissitech-Timestamp')[0].'.'.$r->body(), self::SECRET), $r->header('X-Nissitech-Signature')[0]);
            if ($down) {
                return Http::response('', 503);
            }

            return match (json_decode($r->body(), true)['attachment_id']) {
                $pdfId => Http::response($pdf, 200, ['Content-Type' => 'application/pdf']),
                $txtId => Http::response($txt, 200, ['Content-Type' => 'text/plain']),
                $badId => Http::response('conteúdo trocado no caminho', 200),
            };
        });
        $update = ['update_id' => (string) Str::uuid(), 'type' => 'message', 'protocol' => $ticket['protocol'], 'version' => 2, 'status' => 'in_progress',
            'message' => ['id' => (string) Str::uuid(), 'author' => 'team', 'author_name' => 'Ana', 'body' => 'Segue o passo a passo.', 'sent_at' => now()->toIso8601String(),
                'attachments' => [$ref($pdfId, 'manual.pdf', 'application/pdf', $pdf), $ref($txtId, 'passos.txt', 'text/plain', $txt), $ref($badId, 'planilha.csv', 'text/csv', 'linha;1'),
                    ['id' => (string) Str::uuid(), 'name' => 'x.exe', 'content_type' => 'application/x-msdownload', 'size' => 10, 'sha256' => str_repeat('a', 64), 'fetch_path' => 'https://outro.exemplo/roubo']]]];
        // Central fora do ar durante a busca: a mensagem fica; os anexos aguardam nova tentativa.
        $this->centralUpdate($update)->assertOk()->assertJsonPath('status', 'applied');
        $this->centralUpdate($update)->assertOk()->assertJsonPath('status', 'duplicate');
        $rows = $as(fn () => $att()->orderBy('name')->get());
        $this->assertSame([['manual.pdf', 'pending'], ['passos.txt', 'pending'], ['planilha.csv', 'pending'], ['x.exe', 'rejected']], $rows->map(fn ($a) => [$a->name, $a->status])->all(), 'reentrega não duplica; fora do contrato fica registrado');
        $detail = $this->actingAsDriver($this->driver)->getJson('/api/v1/support/tickets/'.$ticket['id'])->assertOk()->json('data.messages');
        $team = collect($detail)->firstWhere('author', 'team');
        $this->assertSame('Segue o passo a passo.', $team['body']);
        $this->assertSame(['processing', 'processing', 'processing', 'unavailable'], collect($team['attachments'])->sortBy('name')->pluck('status')->values()->all());

        // Central de volta: buscados e validados; o conteúdo trocado falha e fica visível.
        $down = false;
        $as(fn () => $att()->where('status', 'pending')->update(['next_attempt_at' => now()->subMinute()]));
        $this->artisan('n1rota:support:fetch-attachments')->assertSuccessful();
        $this->assertSame(['available', 'available', 'failed'], $as(fn () => $att()->whereIn('name', ['manual.pdf', 'passos.txt', 'planilha.csv'])->orderBy('name')->pluck('status')->all()));
        $this->assertNotNull($as(fn () => $att()->where('name', 'planilha.csv')->value('last_error')));
        $manual = $as(fn () => $att()->where('name', 'manual.pdf')->first());
        Storage::disk('local')->assertExists($manual->storage_path);
        $this->assertStringStartsWith('support-attachments/'.$manual->tenant_id.'/', $manual->storage_path);

        // Download pelo titular, no próprio N1Rota; outro titular não alcança (404).
        $file = $this->actingAsDriver($this->driver)->get('/api/v1/support/tickets/'.$ticket['id'].'/attachments/'.$manual->id)->assertOk();
        $this->assertSame($pdf, $file->getContent());
        $this->assertStringContainsString('attachment; filename="manual.pdf"', (string) $file->headers->get('Content-Disposition'));
        $this->assertSame('nosniff', $file->headers->get('X-Content-Type-Options'));
        $other = $this->registerDriver(email: 'terceiro@exemplo.com.br');
        $this->actingAsDriver($other)->get('/api/v1/support/tickets/'.$ticket['id'].'/attachments/'.$manual->id)->assertNotFound();
        $failed = $as(fn () => $att()->where('name', 'planilha.csv')->value('id'));
        $this->actingAsDriver($this->driver)->get('/api/v1/support/tickets/'.$ticket['id'].'/attachments/'.$failed)->assertNotFound();

        // Recuperação: a falha volta à fila e é buscada de novo (o conteúdo continua divergente → falha de novo, sem perder nada).
        $this->artisan('n1rota:support:fetch-attachments', ['--retry-failed' => true])->assertSuccessful();
        $this->assertSame('failed', $as(fn () => $att()->where('name', 'planilha.csv')->value('status')));
        $this->assertSame(1, (int) $as(fn () => $att()->where('name', 'planilha.csv')->value('attempts')));
        $this->assertSame(4, $as(fn () => $att()->count()));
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
        // Confirmação 2026-11-v2: ecoa update_id, protocolo e mensagem; a duplicata informa o resultado original.
        $this->centralUpdate($update)->assertOk()->assertExactJson(['status' => 'applied', 'update_id' => $update['update_id'], 'protocol' => $ticket['protocol'], 'message_id' => $update['message']['id']]);
        $this->centralUpdate($update)->assertOk()->assertExactJson(['status' => 'duplicate', 'update_id' => $update['update_id'], 'protocol' => $ticket['protocol'], 'message_id' => $update['message']['id'], 'original_status' => 'applied']);
        $this->centralUpdate(['version' => 3] + $update)->assertStatus(409);
        $stale = ['update_id' => (string) Str::uuid(), 'type' => 'status', 'protocol' => $ticket['protocol'], 'version' => 1, 'status' => 'open'];
        $this->centralUpdate($stale)->assertExactJson(['status' => 'stale', 'update_id' => $stale['update_id'], 'protocol' => $ticket['protocol']]);
        $this->centralUpdate($stale)->assertJsonPath('status', 'duplicate')->assertJsonPath('original_status', 'stale');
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
