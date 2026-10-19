<?php

namespace Tests\Feature\Sales;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\Asaas\AsaasClient;
use App\Domain\Billing\Gateway\Asaas\AsaasException;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\ActivationTokens;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Domain\Sales\Notifications\ActivateAccountNotification;
use App\Domain\Sales\Notifications\ResumeCheckoutNotification;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class CommercialJourneyTest extends TestCase
{
    use RefreshTestDatabase;

    private ?array $remote = null;

    private bool $customerCreated = false;

    private bool $timeout = false;

    private int $subscriptionsCreated = 0;

    private int $event = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-10-20 12:00:00');
        config(['n1rota.billing.gateway' => AsaasGateway::NAME, 'n1rota.billing.enforce' => false,
            'n1rota.billing.charges_enabled' => false, 'n1rota.billing.asaas.production' => false,
            'n1rota.billing.asaas.base_url' => 'https://api-sandbox.asaas.com',
            'n1rota.billing.asaas.api_key' => 'sandbox-local-fiction', 'n1rota.billing.asaas.webhook_token' => 'local-webhook']);
        $this->activeTestPlan('commercial-test', '29.90');
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake(function (Request $request) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/v3/customers') {
                if ($request->method() === 'POST') {
                    $this->customerCreated = true;

                    return Http::response(['id' => 'cus_local']);
                }

                return Http::response(['data' => $this->customerCreated ? [['id' => 'cus_local', 'cpfCnpj' => '52998224725']] : []]);
            }
            if ($path === '/v3/subscriptions') {
                if ($request->method() === 'POST') {
                    $this->subscriptionsCreated++;
                    $this->remote = [...$request->data(), 'id' => 'sub_local'];
                    if ($this->timeout) {
                        $this->timeout = false;
                        throw new ConnectionException('Resposta perdida depois da criação remota');
                    }

                    return Http::response($this->remote);
                }

                return Http::response(['data' => $this->remote === null ? [] : [$this->remote]]);
            }
            if ($path === '/v3/subscriptions/sub_local/payments') {
                return Http::response(['data' => [['id' => 'pay_local', 'status' => 'PENDING', 'dueDate' => '2026-10-20', 'invoiceUrl' => 'https://sandbox.asaas.com/i/local']]]);
            }
            if ($path === '/v3/subscriptions/sub_local') {
                if ($request->method() === 'PUT' && $this->remote !== null) {
                    $this->remote = [...$this->remote, ...$request->data()];
                }

                return Http::response($this->remote ?? [], $this->remote === null ? 404 : 200);
            }
            throw new \RuntimeException('Requisição não prevista no mock local');
        });
    }

    public function test_registration_has_no_session_and_all_authentication_shortcuts_remain_blocked(): void
    {
        [$user, $id] = $this->register();
        $this->assertGuest('web');
        $this->assertSame('pending_activation', $user->status->value);
        foreach ([false, true] as $enforce) {
            config(['n1rota.billing.enforce' => $enforce]);
            $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'SenhaCliente2026!'])->assertUnprocessable();
            $this->getJson('/api/v1/me')->assertUnauthorized();
            $this->actingAsDriver($user)->getJson('/api/v1/tenant-context')->assertForbidden();
            $this->freshSession();
        }
        $this->fromSpa()->postJson('/api/v1/auth/forgot-password', ['email' => $user->email])->assertAccepted();
        $this->assertSame(0, DB::table('password_reset_tokens')->count());
        $resetToken = Password::broker()->createToken($user);
        $this->fromSpa()->postJson('/api/v1/auth/reset-password', ['email' => $user->email, 'token' => $resetToken,
            'password' => 'Tentativa2026!', 'password_confirmation' => 'Tentativa2026!'])->assertUnprocessable();
        $this->assertSame('pending_activation', $user->fresh()->status->value);
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->body($user->email))->assertAccepted()->assertJsonPath('data.checkout_id', null);
        $this->assertSame(1, User::query()->where('email', $user->email)->count());
        $this->getJson('/api/v1/sales/intents/'.$id)->assertOk();
        Http::assertNothingSent();
    }

    public function test_both_payment_methods_resume_without_duplicate_and_activate_only_after_verified_payment(): void
    {
        [$user, $id] = $this->register();
        $this->checkout($id, 'pix')->assertOk();
        $this->checkout($id, 'pix')->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
        $this->deliver('PAYMENT_CREATED')->assertOk();
        $this->deliver('PAYMENT_CREDIT_CARD_CAPTURE_REFUSED')->assertOk();
        $this->assertSame('pending_activation', $user->fresh()->status->value);
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $this->event--;
        $this->deliver('PAYMENT_CONFIRMED')->assertOk()->assertJsonPath('data.status', 'duplicate');
        $token = $this->token($user);
        $this->assertGuest('web');
        $this->assertSame('pending_activation', $user->fresh()->status->value);
        $this->activate($token)->assertOk();
        $this->assertAuthenticatedAs($user->fresh());
        $this->assertTrue($user->fresh()->hasVerifiedEmail());
        $this->assertSame('active', $user->fresh()->status->value);
        $this->activate($token)->assertUnprocessable();
        $this->deliver('PAYMENT_RECEIVED')->assertOk();
        $this->deliver('PAYMENT_OVERDUE')->assertOk();
        $this->asTenantOf($user, fn () => $this->assertDatabaseCount('billing.payment_transactions', 1));
        $this->asTenantOf($user, fn () => $this->assertDatabaseCount('billing.subscriptions', 1));
        $this->assertSame(1, $this->subscriptionsCreated);
    }

    public function test_timeout_keeps_stable_reference_and_webhook_can_recover_without_browser_return(): void
    {
        [$user, $id] = $this->register();
        $this->timeout = true;
        $this->checkout($id)->assertStatus(502);
        $this->assertSame(1, $this->subscriptionsCreated);
        $this->assertNotNull(CheckoutIntent::query()->where('public_id', $id)->value('subscription_id'));
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $this->assertSame('paid', CheckoutIntent::query()->where('public_id', $id)->value('status')->value);
        $this->activate($this->token($user))->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
    }

    public function test_timeout_retry_reuses_remote_subscription_for_card(): void
    {
        [, $id] = $this->register();
        $this->timeout = true;
        $this->checkout($id)->assertStatus(502);
        $this->checkout($id)->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
        $this->assertSame('CREDIT_CARD', $this->remote['billingType']);
    }

    public function test_timeout_retry_can_change_to_pix_without_another_subscription(): void
    {
        [, $id] = $this->register();
        $this->timeout = true;
        $this->checkout($id)->assertStatus(502);
        $this->checkout($id, 'pix')->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
        $this->assertSame('PIX', $this->remote['billingType']);
    }

    public function test_stale_subscription_end_does_not_invalidate_a_newer_confirmed_payment(): void
    {
        [$user, $id] = $this->register();
        $this->checkout($id)->assertOk();
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $this->postJson('/api/v1/billing/webhooks/asaas', ['id' => 'evt_stale_end', 'event' => 'SUBSCRIPTION_DELETED',
            'dateCreated' => now()->subDay()->toIso8601String(), 'subscription' => ['id' => 'sub_local']],
            ['asaas-access-token' => 'local-webhook'])->assertOk()->assertJsonPath('data.status', 'ignored');
        $this->activate($this->token($user))->assertOk();
    }

    public function test_refund_before_activation_invalidates_token_and_late_success_cannot_reactivate(): void
    {
        [$user, $id] = $this->register();
        $this->checkout($id)->assertOk();
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $token = $this->token($user);
        $this->deliver('PAYMENT_REFUNDED')->assertOk();
        $this->activate($token)->assertUnprocessable();
        $this->deliver('PAYMENT_RECEIVED')->assertOk();
        $this->assertSame('pending_activation', $user->fresh()->status->value);
        $this->assertSame('requires_review', CheckoutIntent::query()->where('public_id', $id)->first()->status->value);
        $this->asTenantOf($user, fn () => $this->assertDatabaseHas('billing.subscriptions', ['status' => 'canceled']));
        $this->assertGuest('web');
    }

    public function test_refund_after_activation_ends_subscription_without_retroactive_login_block(): void
    {
        [$user, $id] = $this->register();
        $this->checkout($id)->assertOk();
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $this->activate($this->token($user))->assertOk();
        $this->deliver('PAYMENT_REFUNDED')->assertOk();
        $this->assertSame('active', $user->fresh()->status->value);
        config(['n1rota.billing.enforce' => true]);
        $this->freshSession();
        $this->actingAsDriver($user->refresh())->getJson('/api/v1/billing/subscription')->assertOk()->assertJsonPath('data.access.level', 'read_only');
    }

    public function test_expired_token_and_email_delivery_failure_do_not_require_new_payment(): void
    {
        [$user, $id] = $this->register();
        $this->checkout($id)->assertOk();
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $old = $this->token($user);
        $this->travel(49)->hours();
        $this->activate($old)->assertStatus(410);
        $this->fromSpa()->postJson('/api/v1/sales/intents/'.$id.'/activation-resend')->assertAccepted();
        $new = $this->token($user);
        $this->assertNotSame($old, $new);
        $this->activate($new)->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
    }

    public function test_recovery_is_generic_and_only_delivers_secret_link_to_email(): void
    {
        [$user] = $this->register();
        $a = $this->fromSpa()->postJson('/api/v1/sales/recover', ['email' => $user->email])->assertAccepted()->json();
        $b = $this->fromSpa()->postJson('/api/v1/sales/recover', ['email' => 'unknown@example.com'])->assertAccepted()->json();
        $this->assertSame($a, $b);
        Notification::assertSentTo($user, ResumeCheckoutNotification::class);
        $this->assertGuest('web');
    }

    public function test_unpaid_token_and_verified_email_alone_do_not_activate(): void
    {
        [$user, $id] = $this->register();
        $user->markEmailAsVerified();
        app(ActivationTokens::class)->issueAndSend($user, CheckoutIntent::query()->where('public_id', $id)->first());
        $this->activate($this->token($user))->assertConflict();
        $this->fromSpa()->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'SenhaCliente2026!'])->assertUnprocessable();
        $this->checkout($id)->assertOk();
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $this->activate($this->token($user))->assertOk();
    }

    public function test_paid_account_survives_notification_failure_and_can_recover_without_paying_again(): void
    {
        [$user, $id] = $this->register();
        $this->checkout($id)->assertOk();
        Notification::shouldReceive('send')->andThrow(new \RuntimeException('Falha local simulada no envio'));
        $this->deliver('PAYMENT_CONFIRMED')->assertOk();
        $this->assertSame('paid', CheckoutIntent::query()->where('public_id', $id)->first()->status->value);
        $this->assertSame('pending_activation', $user->fresh()->status->value);
        Notification::fake();
        $this->fromSpa()->postJson('/api/v1/sales/intents/'.$id.'/activation-resend')->assertAccepted();
        $this->activate($this->token($user))->assertOk();
        $this->assertSame(1, $this->subscriptionsCreated);
    }

    public function test_existing_accounts_and_rls_are_preserved_and_anonymous_email_cannot_link_them(): void
    {
        $existing = $this->registerDriver(email: 'existing@example.com');
        [$pending, $id] = $this->register();
        $this->checkout($id)->assertOk();
        $this->asTenantOf($existing, fn () => $this->assertDatabaseCount('billing.subscriptions', 0));
        $this->asTenantOf($pending, fn () => $this->assertDatabaseCount('billing.subscriptions', 1));
        $this->fromSpa()->postJson('/api/v1/sales/intents', ['name' => 'Impostor', 'email' => $existing->email, 'accept_terms' => true])->assertConflict();
        $this->assertSame('active', $existing->fresh()->status->value);
        $this->assertFalse($existing->fresh()->commercial_registration);
        $this->fromSpa()->getJson('/api/v1/sales/intents/'.str_repeat('z', 32))->assertNotFound();
        $this->actingAsDriver($existing)->getJson('/api/v1/me')->assertOk();
    }

    public function test_production_mutations_stay_blocked_even_when_gateway_is_selected(): void
    {
        $client = new AsaasClient('$aact_prod_local_fiction', 'https://api.asaas.com', true, false);
        foreach (['/customers', '/subscriptions', '/payments'] as $path) {
            try {
                $client->post($path, []);
                $this->fail('Operação financeira deveria estar bloqueada.');
            } catch (AsaasException $exception) {
                $this->assertStringContainsString('desativadas', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_admin_cannot_skip_pending_activation_and_existing_courtesy_cannot_be_charged_publicly(): void
    {
        [$pending] = $this->register();
        $owner = AdminUser::create(['name' => 'Owner', 'email' => 'owner@example.test',
            'password' => 'SenhaAdmin2026!', 'role' => AdminRole::Owner]);
        $this->freshSession();
        $this->fromSpa()->actingAs($owner, 'admin')->putJson('/api/v1/admin/accounts/'.$pending->id.'/status',
            ['status' => 'active', 'reason' => 'Tentativa sem pagamento'])->assertConflict();
        $driver = $this->registerDriver();
        $this->fromSpa()->actingAs($owner, 'admin')->postJson('/api/v1/admin/evaluation/grants',
            ['user_id' => $driver->id, 'kind' => 'courtesy', 'months' => 6, 'reason' => 'Parceria existente'])->assertCreated();
        $this->freshSession();
        $id = $this->actingAsDriver($driver)->postJson('/api/v1/sales/intents', ['accept_terms' => true])->assertCreated()->json('data.id');
        $this->checkout($id)->assertConflict();
        Http::assertNothingSent();
        $this->asTenantOf($driver, fn () => $this->assertDatabaseCount('billing.subscriptions', 0));
        $this->assertSame('pending_activation', $pending->fresh()->status->value);
    }

    private function register(): array
    {
        $this->freshSession();
        $email = 'new-client@example.com';
        $id = $this->fromSpa()->postJson('/api/v1/auth/register', $this->body($email))->assertCreated()->json('data.checkout_id');

        return [User::query()->where('email', $email)->firstOrFail(), $id];
    }

    private function body(string $email): array
    {
        return ['name' => 'Cliente', 'email' => $email, 'password' => 'SenhaCliente2026!', 'password_confirmation' => 'SenhaCliente2026!', 'profile_type' => 'owner', 'status' => 'active'];
    }

    private function checkout(string $id, string $method = 'credit_card'): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/sales/intents/'.$id.'/checkout', ['payment_method' => $method, 'document' => '52998224725', 'accept_terms' => true]);
    }

    private function deliver(string $event): TestResponse
    {
        return $this->postJson('/api/v1/billing/webhooks/asaas', ['id' => 'evt_'.(++$this->event), 'event' => $event, 'dateCreated' => now()->toIso8601String(),
            'payment' => ['id' => 'pay_local', 'subscription' => 'sub_local', 'value' => 29.90, 'dueDate' => '2026-10-20']], ['asaas-access-token' => 'local-webhook']);
    }

    private function token(User $user): string
    {
        $notification = Notification::sent($user, ActivateAccountNotification::class)->last();
        $this->assertNotNull($notification);
        parse_str(parse_url($notification->toMail($user)->actionUrl, PHP_URL_QUERY), $query);

        return $query['token'];
    }

    private function activate(string $token): TestResponse
    {
        return $this->fromSpa()->postJson('/api/v1/activation', ['token' => $token, 'password' => 'NovaSenha2026!', 'password_confirmation' => 'NovaSenha2026!']);
    }

    private function freshSession(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }
}
