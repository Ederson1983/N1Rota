<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Gateway\Asaas\AsaasClient;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class RealChargesApiTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_direct_subscription_requests_cannot_create_real_charges_without_authorization(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $driver = $this->registerDriver();
        $this->app->instance('env', 'production');
        config([
            'n1rota.billing.gateway' => 'asaas',
            'n1rota.billing.charges_enabled' => false,
            'n1rota.billing.asaas.production' => true,
            'n1rota.billing.asaas.api_key' => '$aact_prod_ficticia',
            'n1rota.billing.asaas.base_url' => AsaasClient::PRODUCTION_BASE_URL,
            'n1rota.billing.asaas.webhook_token' => 'token-ficticio-sem-acesso-real',
        ]);

        foreach ([false, true] as $enforce) {
            config(['n1rota.billing.enforce' => $enforce]);
            $this->actingAsDriver($driver)->getJson('/api/v1/billing/subscription')
                ->assertOk()->assertJsonPath('data.gateway.available', false);
            // Em produção o middleware CSRF fica ativo também durante este teste.
            $this->withSession(['_token' => 'csrf-token-de-teste'])
                ->withHeader('X-CSRF-TOKEN', 'csrf-token-de-teste')
                ->actingAsDriver($driver)->postJson('/api/v1/billing/subscription', [
                    'plan_code' => 'n1rota-mensal', 'payment_method' => 'pix',
                    'accept_terms' => true, 'document' => '00000000000',
                ])->assertStatus(503)->assertJsonPath('error.code', 'billing_unavailable');
        }

        $this->assertRowsPerTenant('billing.subscriptions', [[$driver, 0]]);
        $this->assertRowsPerTenant('billing.payment_transactions', [[$driver, 0]]);
        Http::assertNothingSent();
    }
}
