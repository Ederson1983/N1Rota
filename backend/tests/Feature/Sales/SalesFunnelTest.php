<?php

namespace Tests\Feature\Sales;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\Attribution;
use App\Domain\Sales\ConversionPlatforms;
use App\Domain\Sales\Jobs\DispatchConversion;
use App\Domain\Sales\Models\CheckoutSession;
use App\Domain\Sales\Notifications\ActivateAccountNotification;
use App\Domain\Sales\Notifications\SubscriptionConfirmedNotification;
use App\Domain\Sales\SimulatedCheckoutProvider;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Funil comercial com o provedor SIMULADO (sem dinheiro real): identificação,
 * checkout, webhooks (aprovado, pendente, recusado, abandonado, repetidos,
 * fora de ordem), provisionamento sem duplicidade, ativação e conversões.
 */
final class SalesFunnelTest extends TestCase
{
    use RefreshTestDatabase;

    private const SECRET = 'segredo-de-teste-do-webhook';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'n1rota.billing.gateway' => SimulatedGateway::NAME,
            'n1rota.billing.simulated_webhook_secret' => self::SECRET,
            'n1rota.sales.default_plan' => 'teste-funil',
            'n1rota.marketing.meta' => ['pixel_id' => '', 'capi_enabled' => false, 'capi_token' => '', 'test_event_code' => '', 'graph_version' => 'v21.0'],
        ]);

        DB::connection(config('n1rota.database.migrations_connection'))->statement(
            "insert into billing.plans (id, code, name, price_amount, currency, billing_interval, status, is_test, created_at, updated_at)
             values (gen_random_uuid(), 'teste-funil', 'Plano de teste (simulado)', 29.90, 'BRL', 'month', 'active', true, now(), now())
             on conflict (code) do nothing",
        );

        Notification::fake();
    }

    public function test_offer_comes_from_the_server_plan_and_is_marked_as_test(): void
    {
        $this->getJson('/api/v1/sales/offer')
            ->assertOk()
            ->assertJsonPath('data.plan.code', 'teste-funil')
            ->assertJsonPath('data.plan.price_amount', '29.90')
            ->assertJsonPath('data.plan.is_test', true)
            ->assertJsonPath('data.checkout_available', true)
            ->assertJsonPath('data.simulated', true);
    }

    public function test_identification_creates_a_lead_and_intent_with_sanitized_attribution(): void
    {
        $response = $this->identify('Carla Souza', 'Carla@Exemplo.com', attribution: [
            'utm_source' => 'Instagram',
            'utm_campaign' => 'lancamento',
            'utm_content' => 'carla@exemplo.com',
            'utm_term' => str_repeat('x', 300),
            'fbclid' => 'IwAR123abc',
            'gclid' => '<script>',
            'landing_path' => '/produtos/n1rota/',
        ], advertising: true)->assertCreated();

        $publicId = $response->json('data.id');
        $this->assertSame(32, strlen($publicId));
        $response->assertJsonPath('data.status', 'identified')->assertJsonPath('data.email_hint', 'c****@e****.com');
        $this->assertNotNull($response->json('data.lead_event_id'));

        $attribution = json_decode((string) DB::scalar('select attribution from sales.checkout_intents where public_id = ?', [$publicId]), true);
        $this->assertEqualsCanonicalizing(['utm_source' => 'instagram', 'utm_campaign' => 'lancamento', 'fbclid' => 'IwAR123abc', 'landing_path' => '/produtos/n1rota/'], $attribution);
        $this->assertSame('carla@exemplo.com', DB::scalar('select email from sales.leads'));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'lead'"));
    }

    public function test_campaign_ids_and_dates_are_kept_while_contact_data_is_dropped(): void
    {
        $kept = Attribution::sanitize([
            'utm_campaign' => 'lancamento-2026-10-14',
            'utm_content' => '120210987654321098',
            'utm_term' => 'fluxo-local-1792015011085',
        ], false);
        $this->assertSame(['utm_campaign' => 'lancamento-2026-10-14', 'utm_content' => '120210987654321098', 'utm_term' => 'fluxo-local-1792015011085'], $kept);

        $dropped = Attribution::sanitize([
            'utm_campaign' => '(51) 99916-1286',
            'utm_content' => '+55 51 999161286',
            'utm_term' => '123.456.789-00',
            'utm_source' => 'joao@exemplo.com',
        ], false);
        $this->assertSame([], $dropped);
    }

    public function test_click_ids_are_not_stored_without_advertising_consent(): void
    {
        $publicId = $this->identify('Ana', 'ana@exemplo.com', attribution: ['utm_source' => 'facebook', 'fbclid' => 'abc', 'gclid' => 'def'])->json('data.id');

        $attribution = json_decode((string) DB::scalar('select attribution from sales.checkout_intents where public_id = ?', [$publicId]), true);
        $this->assertSame(['utm_source' => 'facebook'], $attribution);
    }

    public function test_repeated_identification_reuses_the_lead_and_intent(): void
    {
        $first = $this->identify('Ana', 'ana@exemplo.com')->json('data.id');
        $second = $this->identify('Ana Lima', 'ana@exemplo.com')->json('data.id');

        $this->assertSame($first, $second);
        $this->assertSame(1, (int) DB::scalar('select count(*) from sales.leads'));
        $this->assertSame('Ana Lima', DB::scalar('select name from sales.leads'));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'lead'"));
    }

    public function test_email_of_existing_account_must_sign_in_instead_of_being_linked(): void
    {
        $this->registerDriver(email: 'motorista@exemplo.com');

        $this->identify('Outra pessoa', 'motorista@exemplo.com')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'account_exists');
        $this->assertSame(0, (int) DB::scalar('select count(*) from sales.checkout_intents'));
    }

    public function test_price_currency_and_period_from_the_browser_are_ignored(): void
    {
        $publicId = $this->fromSpa()->postJson('/api/v1/sales/intents', [
            'name' => 'Bruno',
            'email' => 'bruno@exemplo.com',
            'price_amount' => '0.01',
            'currency' => 'USD',
            'billing_interval' => 'year',
            'accept_terms' => true,
        ])->assertCreated()->json('data.id');

        $this->checkout($publicId)->assertOk();
        $this->assertSame('29.90', DB::scalar("select value from sales.funnel_events where event_name = 'initiate_checkout'"));
        $this->assertSame('BRL', DB::scalar("select currency from sales.funnel_events where event_name = 'initiate_checkout'"));

        $this->deliver($publicId, 'approve');
        $this->assertSame('29.90', DB::scalar("select value from sales.funnel_events where event_name = 'purchase'"));
    }

    public function test_checkout_reentry_reuses_the_open_session_and_does_not_duplicate_initiate_checkout(): void
    {
        $publicId = $this->identify('Bruno', 'bruno@exemplo.com')->json('data.id');

        $first = $this->checkout($publicId)->assertOk()->json('data');
        $second = $this->checkout($publicId)->assertOk()->json('data');

        $this->assertSame($first['checkout_url'], $second['checkout_url']);
        $this->assertStringContainsString('/pagamento-simulado/sim_chk_', $first['checkout_url']);
        $this->assertSame(1, (int) DB::scalar('select count(*) from sales.checkout_sessions'));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'initiate_checkout'"));
    }

    public function test_approved_payment_provisions_user_tenant_and_active_subscription_once(): void
    {
        $publicId = $this->identify('Carla Souza', 'carla@exemplo.com', advertising: true)->json('data.id');
        $this->checkout($publicId);

        $this->assertSame('processed', $this->deliver($publicId, 'approve'));

        $user = User::query()->where('email', 'carla@exemplo.com')->sole();
        $this->assertNull($user->email_verified_at);
        $this->assertSame(1, (int) DB::scalar('select count(*) from core.tenant_memberships where user_id = ?', [$user->id]));
        $this->asTenantOf($user, function (): void {
            $this->assertSame('active', DB::scalar('select status from billing.subscriptions'));
            $this->assertSame(1, (int) DB::scalar("select count(*) from billing.payment_transactions where status = 'succeeded'"));
        });
        $this->getJson("/api/v1/sales/intents/{$publicId}")
            ->assertJsonPath('data.status', 'paid')
            ->assertJsonPath('data.is_simulated', true);
        $this->assertNotNull(DB::scalar("select id from sales.funnel_events where event_name = 'purchase'"));
        Notification::assertSentTo($user, ActivateAccountNotification::class);
    }

    public function test_repeated_and_redelivered_approval_webhooks_never_duplicate_account_subscription_or_purchase(): void
    {
        $publicId = $this->identify('Carla', 'carla@exemplo.com')->json('data.id');
        $this->checkout($publicId);

        $this->assertSame('processed', $this->deliver($publicId, 'approve', 'evt_aprovado_1'));
        // Reentrega do mesmo evento (mesmo id) e um segundo evento de aprovação (id novo) para a mesma sessão.
        $this->assertSame('duplicate', $this->deliver($publicId, 'approve', 'evt_aprovado_1'));
        $this->assertSame('ignored', $this->deliver($publicId, 'approve', 'evt_aprovado_2'));

        $this->assertSame(1, (int) DB::scalar("select count(*) from core.users where email = 'carla@exemplo.com'"));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'purchase'"));
        $user = User::query()->where('email', 'carla@exemplo.com')->sole();
        $this->asTenantOf($user, fn () => $this->assertSame(1, (int) DB::scalar('select count(*) from billing.subscriptions')));
    }

    public function test_purchase_event_is_unique_per_intent_at_database_level(): void
    {
        $publicId = $this->identify('Carla', 'carla@exemplo.com')->json('data.id');
        $this->checkout($publicId);
        $this->deliver($publicId, 'approve');
        $intentId = DB::scalar('select id from sales.checkout_intents');

        $inserted = DB::selectOne("insert into sales.funnel_events (id, event_name, intent_id, source) values (gen_random_uuid(), 'purchase', ?, 'server') on conflict do nothing returning id", [$intentId]);
        $this->assertNull($inserted);
    }

    public function test_pending_then_late_approval_activates_and_late_older_events_do_not_regress(): void
    {
        $publicId = $this->identify('Davi', 'davi@exemplo.com')->json('data.id');
        $this->checkout($publicId);

        $this->deliver($publicId, 'pending');
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'payment_pending');
        $this->assertNull(User::query()->where('email', 'davi@exemplo.com')->first());
        // Pendente: não abre outra cobrança.
        $this->checkout($publicId)->assertStatus(409)->assertJsonPath('error.code', 'payment_pending');

        $this->deliver($publicId, 'approve');
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'paid');

        // Recusa chegando depois da aprovação (fora de ordem) é ignorada.
        $this->assertSame('ignored', $this->deliver($publicId, 'decline'));
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'paid');
    }

    public function test_declined_payment_allows_a_new_attempt_without_creating_an_account(): void
    {
        $publicId = $this->identify('Eva', 'eva@exemplo.com')->json('data.id');
        $firstUrl = $this->checkout($publicId)->json('data.checkout_url');

        $this->deliver($publicId, 'decline');
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'payment_declined');
        $this->assertNull(User::query()->where('email', 'eva@exemplo.com')->first());

        $secondUrl = $this->checkout($publicId)->assertOk()->json('data.checkout_url');
        $this->assertNotSame($firstUrl, $secondUrl);
        $this->deliver($publicId, 'approve');
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'paid');
    }

    public function test_abandoned_checkout_and_expiry_are_maintained_and_block_payment_page(): void
    {
        $publicId = $this->identify('Fabio', 'fabio@exemplo.com')->json('data.id');
        $this->checkout($publicId);

        $this->deliver($publicId, 'cancel');
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'abandoned');

        // Sessão aberta e vencida → abandono pela manutenção agendada.
        $this->checkout($publicId)->assertOk();
        DB::update("update sales.checkout_sessions set expires_at = now() - interval '1 minute' where status = 'open'");
        Artisan::call('n1rota:sales:maintain');
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'abandoned');

        DB::update("update sales.checkout_intents set expires_at = now() - interval '1 minute'");
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'expired');
        $this->checkout($publicId)->assertStatus(410)->assertJsonPath('error.code', 'intent_expired');
    }

    public function test_success_page_without_confirmed_payment_shows_no_purchase_and_no_activation(): void
    {
        $publicId = $this->identify('Gil', 'gil@exemplo.com')->json('data.id');
        $this->checkout($publicId);

        $this->getJson("/api/v1/sales/intents/{$publicId}?retorno=1")
            ->assertJsonPath('data.status', 'checkout_open')
            ->assertJsonPath('data.purchase_event_id', null);
        $this->assertSame(0, (int) DB::scalar('select count(*) from sales.activation_tokens'));
        $this->assertNull(User::query()->where('email', 'gil@exemplo.com')->first());
    }

    public function test_activation_link_sets_password_verifies_email_logs_in_and_is_single_use(): void
    {
        $publicId = $this->identify('Carla', 'carla@exemplo.com')->json('data.id');
        $this->checkout($publicId);
        $this->deliver($publicId, 'approve');
        $user = User::query()->where('email', 'carla@exemplo.com')->sole();
        $token = $this->activationToken($user);

        // Só o hash está no banco.
        $this->assertSame(0, (int) DB::scalar('select count(*) from sales.activation_tokens where token_hash = ?', [$token]));
        $this->fromSpa()->postJson('/api/v1/activation/inspect', ['token' => $token])->assertOk()->assertJsonPath('data.email', 'carla@exemplo.com');

        $this->fromSpa()->postJson('/api/v1/activation', ['token' => $token, 'password' => 'Senha-Forte-2026', 'password_confirmation' => 'Senha-Forte-2026'])
            ->assertOk()
            ->assertJsonPath('data.email', 'carla@exemplo.com');

        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->getJson("/api/v1/sales/intents/{$publicId}")->assertJsonPath('data.status', 'activated');
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'account_activated'"));
        $this->fromSpa()->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.email', 'carla@exemplo.com');

        $this->fromSpa()->postJson('/api/v1/activation', ['token' => $token, 'password' => 'Outra-Senha-2026', 'password_confirmation' => 'Outra-Senha-2026'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'invalid_activation_link');
    }

    public function test_expired_activation_link_can_be_resent_and_old_links_stop_working(): void
    {
        $publicId = $this->identify('Carla', 'carla@exemplo.com')->json('data.id');
        $this->checkout($publicId);
        $this->deliver($publicId, 'approve');
        $user = User::query()->where('email', 'carla@exemplo.com')->sole();
        $old = $this->activationToken($user);

        DB::update("update sales.activation_tokens set expires_at = now() - interval '1 minute'");
        $this->fromSpa()->postJson('/api/v1/activation/inspect', ['token' => $old])->assertStatus(410)->assertJsonPath('error.code', 'activation_expired');

        $this->fromSpa()->postJson("/api/v1/sales/intents/{$publicId}/activation-resend")->assertStatus(202);
        Notification::assertSentToTimes($user, ActivateAccountNotification::class, 2);
        $new = $this->activationToken($user, 1);
        $this->assertNotSame($old, $new);
        $this->fromSpa()->postJson('/api/v1/activation/inspect', ['token' => $new])->assertOk();
        $this->fromSpa()->postJson('/api/v1/activation/inspect', ['token' => $old])->assertStatus(422);
    }

    public function test_activation_is_blocked_without_financial_confirmation(): void
    {
        $publicId = $this->identify('Hugo', 'hugo@exemplo.com')->json('data.id');
        $this->checkout($publicId);
        $this->deliver($publicId, 'pending');

        $this->fromSpa()->postJson("/api/v1/sales/intents/{$publicId}/activation-resend")->assertStatus(202);
        Notification::assertNothingSent();
        $this->assertSame(0, (int) DB::scalar('select count(*) from sales.activation_tokens'));
        $this->fromSpa()->postJson('/api/v1/activation', ['token' => Str::random(64), 'password' => 'Senha-Forte-2026', 'password_confirmation' => 'Senha-Forte-2026'])
            ->assertStatus(422);
    }

    public function test_signed_in_driver_subscribes_on_own_account_and_existing_subscription_blocks_duplicates(): void
    {
        $driver = $this->registerDriver(email: 'motorista@exemplo.com');

        $publicId = $this->actingAsDriver($driver)->postJson('/api/v1/sales/intents', ['consent' => ['advertising' => false], 'accept_terms' => true])
            ->assertCreated()
            ->assertJsonPath('data.existing_account', true)
            ->json('data.id');
        $this->actingAsDriver($driver)->postJson("/api/v1/sales/intents/{$publicId}/checkout")->assertOk();
        $this->deliver($publicId, 'approve');

        $this->assertSame(1, (int) DB::scalar("select count(*) from core.users where email = 'motorista@exemplo.com'"));
        $this->asTenantOf($driver, fn () => $this->assertSame('active', DB::scalar('select status from billing.subscriptions')));
        Notification::assertSentTo($driver, SubscriptionConfirmedNotification::class);
        Notification::assertNotSentTo($driver, ActivateAccountNotification::class);

        $second = $this->actingAsDriver($driver)->postJson('/api/v1/sales/intents', ['accept_terms' => true])->assertCreated()->json('data.id');
        $this->actingAsDriver($driver)->postJson("/api/v1/sales/intents/{$second}/checkout")
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'subscription_exists');
    }

    public function test_paying_twice_for_an_account_with_open_subscription_goes_to_review_without_duplicates(): void
    {
        $first = $this->identify('Iris', 'iris@exemplo.com')->json('data.id');
        $this->checkout($first);
        // Segunda intenção do mesmo interessado, com outro plano, aberta antes da primeira compra.
        DB::connection(config('n1rota.database.migrations_connection'))->statement(
            "insert into billing.plans (id, code, name, price_amount, currency, billing_interval, status, is_test, created_at, updated_at)
             values (gen_random_uuid(), 'teste-anual', 'Plano anual de teste', 299.00, 'BRL', 'year', 'active', true, now(), now()) on conflict (code) do nothing",
        );
        $second = $this->identify('Iris', 'iris@exemplo.com', plan: 'teste-anual')->json('data.id');
        $this->assertNotSame($first, $second);
        $this->checkout($second);

        $this->deliver($first, 'approve');
        $this->deliver($second, 'approve');

        $this->assertSame(1, (int) DB::scalar("select count(*) from core.users where email = 'iris@exemplo.com'"));
        $this->getJson("/api/v1/sales/intents/{$second}")->assertJsonPath('data.status', 'requires_review');
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'duplicate_payment'"));
        $user = User::query()->where('email', 'iris@exemplo.com')->sole();
        $this->asTenantOf($user, fn () => $this->assertSame(1, (int) DB::scalar('select count(*) from billing.subscriptions')));
    }

    public function test_conversions_are_not_dispatched_without_consent_or_credentials_and_sent_once_when_enabled(): void
    {
        Queue::fake();

        $noConsent = $this->identify('Joana', 'joana@exemplo.com', advertising: false)->json('data.id');
        $this->checkout($noConsent);
        $this->deliver($noConsent, 'approve');
        $this->assertSame('no_consent', DB::scalar("select d.status from sales.conversion_dispatches d join sales.funnel_events e on e.id = d.funnel_event_id where e.event_name = 'purchase' and d.platform = 'meta'"));

        $disabled = $this->identify('Karen', 'karen@exemplo.com', advertising: true)->json('data.id');
        $this->checkout($disabled);
        $this->deliver($disabled, 'approve');
        // Lead, InitiateCheckout e Purchase: uma linha por evento, todas desligadas (sem credenciais).
        $this->assertSame(3, (int) DB::scalar("select count(*) from sales.conversion_dispatches d join sales.funnel_events e on e.id = d.funnel_event_id join sales.checkout_intents i on i.id = e.intent_id where i.public_id = ? and d.status = 'disabled' and d.platform = 'meta'", [$disabled]));
        Queue::assertNothingPushed();

        config(['n1rota.marketing.meta' => ['pixel_id' => '123', 'capi_enabled' => true, 'capi_token' => 'token-de-teste', 'test_event_code' => '', 'graph_version' => 'v21.0']]);
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        $enabled = $this->identify('Lia', 'lia@exemplo.com', attribution: ['fbclid' => 'fb-click-1'], advertising: true)->json('data.id');
        $this->checkout($enabled);
        $this->deliver($enabled, 'approve');

        $dispatchId = DB::scalar("select d.id from sales.conversion_dispatches d join sales.funnel_events e on e.id = d.funnel_event_id join sales.checkout_intents i on i.id = e.intent_id where i.public_id = ? and e.event_name = 'purchase' and d.platform = 'meta'", [$enabled]);
        $purchaseId = DB::scalar("select e.id from sales.funnel_events e join sales.checkout_intents i on i.id = e.intent_id where i.public_id = ? and e.event_name = 'purchase'", [$enabled]);
        Queue::assertPushed(DispatchConversion::class, fn (DispatchConversion $job) => $job->dispatchId === $dispatchId);

        (new DispatchConversion($dispatchId))->handle(app(ConversionPlatforms::class));
        (new DispatchConversion($dispatchId))->handle(app(ConversionPlatforms::class));

        Http::assertSentCount(1);
        Http::assertSent(function ($request) use ($purchaseId) {
            $event = $request['data'][0];

            return $event['event_name'] === 'Purchase'
                && $event['event_id'] === $purchaseId
                && $event['user_data']['em'][0] === hash('sha256', 'lia@exemplo.com')
                && str_ends_with($event['user_data']['fbc'], '.fb-click-1')
                && $request->hasHeader('Authorization', 'Bearer token-de-teste');
        });
        $this->assertSame('sent', DB::scalar('select status from sales.conversion_dispatches where id = ?', [$dispatchId]));
    }

    public function test_renewal_is_recorded_separately_from_acquisition(): void
    {
        $publicId = $this->identify('Mara', 'mara@exemplo.com')->json('data.id');
        $this->checkout($publicId);
        $this->deliver($publicId, 'approve');
        $ref = DB::scalar('select provider_subscription_ref from sales.checkout_intents');

        $payload = [
            'id' => 'evt_renovacao',
            'type' => 'payment_succeeded',
            'subscription_ref' => $ref,
            'occurred_at' => now()->addMonth()->toIso8601String(),
            'payment' => ['reference' => 'sim_pay_renovacao', 'amount' => '29.90', 'currency' => 'BRL'],
            'period' => ['start' => now()->addMonth()->toIso8601String(), 'end' => now()->addMonths(2)->toIso8601String()],
        ];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->call('POST', '/api/v1/billing/webhooks/simulated', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_N1ROTA_TIMESTAMP' => (string) now()->getTimestamp(),
            'HTTP_X_N1ROTA_SIGNATURE' => hash_hmac('sha256', now()->getTimestamp().'.'.$body, self::SECRET),
        ], content: $body)->assertOk()->assertJsonPath('data.status', 'processed');

        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'purchase'"));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'subscription_renewed'"));
    }

    public function test_beacon_counts_landing_views_only_with_analytics_consent_and_without_personal_data(): void
    {
        $send = fn (array $payload) => $this->call('POST', '/api/v1/sales/beacon', server: ['CONTENT_TYPE' => 'text/plain'], content: json_encode($payload));

        $send(['event' => 'landing_view', 'path' => '/produtos/n1rota/', 'utm' => ['utm_source' => 'instagram']])->assertStatus(202);
        $send(['event' => 'landing_view', 'consent' => 'analytics', 'path' => '/produtos/n1rota/', 'utm' => ['utm_source' => 'instagram', 'utm_campaign' => 'joao@exemplo.com']])->assertStatus(202);
        $send(['event' => 'purchase', 'consent' => 'analytics'])->assertStatus(202);

        $rows = DB::select('select event_name, source, path, utm_source, utm_campaign from sales.funnel_events');
        $this->assertCount(1, $rows);
        $this->assertSame(['landing_view', 'browser', '/produtos/n1rota/', 'instagram', null], array_values((array) $rows[0]));
    }

    public function test_simulated_checkout_does_not_exist_outside_local_and_testing(): void
    {
        $publicId = $this->identify('Nina', 'nina@exemplo.com')->json('data.id');
        $reference = basename((string) $this->checkout($publicId)->json('data.checkout_url'));

        config(['n1rota.billing.gateway' => null]);
        $this->getJson("/api/v1/sales/simulated-checkout/{$reference}")->assertNotFound();
        $this->fromSpa()->postJson("/api/v1/sales/simulated-checkout/{$reference}/approve")->assertNotFound();
        $this->assertNull(User::query()->where('email', 'nina@exemplo.com')->first());
    }

    public function test_marketing_config_exposes_no_server_tokens(): void
    {
        config(['n1rota.marketing.meta.capi_token' => 'segredo', 'n1rota.marketing.google.access_token' => 'segredo-google']);

        $content = $this->getJson('/api/v1/marketing/config')->assertOk()->getContent();
        $this->assertStringNotContainsString('segredo', (string) $content);
    }

    public function test_admin_funnel_reports_real_events_separating_simulated_and_without_personal_data(): void
    {
        $admin = AdminUser::create(['name' => 'Vera', 'email' => 'vera@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Viewer]);

        $this->fromSpa()->actingAs($admin, 'admin')->getJson('/api/v1/admin/funnel')
            ->assertOk()
            ->assertJsonPath('data.cohort.identified', 0)
            ->assertJsonPath('data.by_source', []);

        $paid = $this->identify('Olga', 'olga@exemplo.com', attribution: ['utm_source' => 'instagram', 'utm_campaign' => 'teste-a'])->json('data.id');
        $this->checkout($paid);
        $this->deliver($paid, 'approve');
        $abandoned = $this->identify('Paulo', 'paulo@exemplo.com', attribution: ['utm_source' => 'google'])->json('data.id');
        $this->checkout($abandoned);
        $this->deliver($abandoned, 'cancel');
        $this->identify('Quésia', 'quesia@exemplo.com');

        // Dados reais: o provedor é simulado, então nada entra nos números reais.
        $this->fromSpa()->actingAs($admin, 'admin')->getJson('/api/v1/admin/funnel')
            ->assertOk()
            ->assertJsonPath('data.events', [])
            ->assertJsonPath('data.cohort.paid', 0);

        $response = $this->fromSpa()->actingAs($admin, 'admin')->getJson('/api/v1/admin/funnel?simulados=1')->assertOk()
            ->assertJsonPath('data.cohort.identified', 3)
            ->assertJsonPath('data.cohort.checkout_started', 2)
            ->assertJsonPath('data.cohort.paid', 1)
            ->assertJsonPath('data.cohort.abandoned_or_expired', 1)
            ->assertJsonPath('data.events.purchase.count', 1)
            ->assertJsonPath('data.events.purchase.value', '29.90');

        $instagram = collect($response->json('data.by_source'))->firstWhere('source', 'instagram');
        $this->assertSame(['source' => 'instagram', 'campaign' => 'teste-a', 'identified' => 1, 'checkout_started' => 1, 'purchases' => 1, 'revenue' => '29.90'], $instagram);
        $this->assertStringNotContainsString('olga', strtolower((string) $response->getContent()));

        // Motorista nunca acessa o painel (sessões separadas, como em navegadores distintos).
        $this->app['session']->driver()->flush();
        $this->app['auth']->forgetGuards();
        $this->actingAsDriver($this->registerDriver())->getJson('/api/v1/admin/funnel')->assertUnauthorized();
    }

    public function test_per_email_limit_is_not_shared_by_requests_without_email(): void
    {
        // Envios sem e-mail (formulário incompleto) não consomem um limite global comum.
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->fromSpa()->postJson('/api/v1/sales/intents', ['accept_terms' => true])->assertUnprocessable();
        }
        $this->identify('Bruno', 'bruno@exemplo.com')->assertCreated();

        // O limite por e-mail continua valendo para o mesmo endereço.
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->identify('Bruno', 'bruno@exemplo.com');
        }
        $this->identify('Bruno', 'bruno@exemplo.com')->assertTooManyRequests();
    }

    // ---------- auxiliares ----------

    /** @param  array<string, string>  $attribution */
    private function identify(string $name, string $email, array $attribution = [], bool $advertising = false, string $plan = 'teste-funil'): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/sales/intents', [
            'plan_code' => $plan,
            'name' => $name,
            'email' => $email,
            'attribution' => $attribution,
            'consent' => ['analytics' => true, 'advertising' => $advertising],
            'accept_terms' => true,
        ]);
    }

    private function checkout(string $publicId): TestResponse
    {
        return $this->fromSpa()->postJson("/api/v1/sales/intents/{$publicId}/checkout");
    }

    private function deliver(string $publicId, string $outcome, ?string $eventId = null): string
    {
        $session = CheckoutSession::query()
            ->whereHas('intent', fn ($query) => $query->where('public_id', $publicId))
            ->latest()
            ->firstOrFail();

        return app(SimulatedCheckoutProvider::class)->deliver($session, $outcome, $eventId);
    }

    private function activationToken(User $user, int $index = 0): string
    {
        $tokens = [];
        Notification::assertSentTo($user, ActivateAccountNotification::class, function (ActivateAccountNotification $notification) use (&$tokens, $user) {
            preg_match('/token=([A-Za-z0-9]+)/', $notification->toMail($user)->actionUrl, $match);
            $tokens[] = $match[1];

            return true;
        });

        return $tokens[$index];
    }
}
