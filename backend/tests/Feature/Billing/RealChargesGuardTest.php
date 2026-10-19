<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Gateway\Asaas\AsaasClient;
use App\Domain\Billing\Gateway\Asaas\AsaasException;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Gateway\GatewayRegistry;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Sem banco e sem rede: autorização explícita, independente de enforce. */
final class RealChargesGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['https://api.asaas.com/v3/*' => Http::response(['id' => 'ficticio']),
            'https://api-sandbox.asaas.com/v3/*' => Http::response(['id' => 'sandbox-ficticio'])]);
    }

    public function test_real_mutations_are_blocked_by_default_before_any_request(): void
    {
        $client = new AsaasClient('$aact_prod_ficticia', AsaasClient::PRODUCTION_BASE_URL, production: true);

        foreach (['post', 'put'] as $method) {
            try {
                $client->{$method}('/subscriptions', ['value' => 29.90]);
                $this->fail('Mutação real sem autorização deveria falhar.');
            } catch (AsaasException $exception) {
                $this->assertStringContainsString('Cobranças reais desativadas', $exception->getMessage());
            }
        }

        Http::assertNothingSent();
    }

    public function test_real_reads_and_deletions_remain_available_without_charges(): void
    {
        $client = new AsaasClient('$aact_prod_ficticia', AsaasClient::PRODUCTION_BASE_URL, production: true);

        $this->assertSame('ficticio', $client->get('/payments/pay_ficticio')['id']);
        $this->assertSame('ficticio', $client->delete('/payments/pay_ficticio')['id']);
        Http::assertSentCount(2);
    }

    public function test_sandbox_mutations_remain_available_without_real_charges_authorization(): void
    {
        $client = new AsaasClient('chave-sandbox-ficticia');

        $this->assertSame('sandbox-ficticio', $client->post('/subscriptions')['id']);
        $this->assertSame('sandbox-ficticio', $client->put('/subscriptions/sub_ficticia')['id']);
        Http::assertSentCount(2);
    }

    public function test_registry_requires_explicit_authorization_regardless_of_access_enforcement(): void
    {
        $this->configureProduction();
        $registry = app(GatewayRegistry::class);

        foreach ([false, true] as $enforce) {
            config(['n1rota.billing.enforce' => $enforce]);
            foreach ([null, false, 'false', 'true', 1] as $authorization) {
                config(['n1rota.billing.charges_enabled' => $authorization]);
                $this->assertNull($registry->current());
                $this->assertInstanceOf(AsaasGateway::class, $registry->forProvider('asaas'));
            }
        }

        config(['n1rota.billing.charges_enabled' => true]);
        $this->assertInstanceOf(AsaasGateway::class, $registry->current());
        Http::assertNothingSent();
    }

    public function test_container_client_also_blocks_direct_real_mutations_without_authorization(): void
    {
        $this->configureProduction();
        config(['n1rota.billing.charges_enabled' => false]);

        try {
            app(AsaasClient::class)->post('/subscriptions');
            $this->fail('Cliente direto não pode contornar a autorização.');
        } catch (AsaasException $exception) {
            $this->assertStringContainsString('Cobranças reais desativadas', $exception->getMessage());
        }

        Http::assertNothingSent();
    }

    public function test_receiving_real_webhooks_does_not_enable_commercial_operations(): void
    {
        $this->configureProduction();
        config([
            'n1rota.billing.gateway' => '',
            'n1rota.billing.charges_enabled' => false,
            'n1rota.billing.enforce' => false,
        ]);

        $registry = app(GatewayRegistry::class);
        $this->assertInstanceOf(AsaasGateway::class, $registry->forWebhook('asaas'));
        $this->assertNull($registry->current());
        $this->assertNull($registry->forProvider('asaas'));
        $this->assertNull($registry->forWebhook('simulated'));
        $this->assertNull($registry->forWebhook('unknown'));

        foreach (['/customers', '/subscriptions', '/payments'] as $path) {
            try {
                app(AsaasClient::class)->post($path);
                $this->fail('Recepção de webhook liberou uma operação de cobrança.');
            } catch (AsaasException) {
            }
        }

        Http::assertNothingSent();
    }

    public function test_container_injection_honors_explicit_authorization_for_real_mutations(): void
    {
        $this->configureProduction();
        config(['n1rota.billing.charges_enabled' => true]);

        $this->assertInstanceOf(AsaasGateway::class, app(GatewayRegistry::class)->current());
        $client = app(AsaasClient::class);
        $this->assertSame('ficticio', $client->post('/subscriptions')['id']);
        $this->assertSame('ficticio', $client->put('/subscriptions/sub_ficticia')['id']);
        Http::assertSentCount(2);
    }

    private function configureProduction(): void
    {
        $this->app->instance('env', 'production');
        config([
            'n1rota.billing.gateway' => AsaasGateway::NAME,
            'n1rota.billing.asaas.production' => true,
            'n1rota.billing.asaas.api_key' => '$aact_prod_ficticia',
            'n1rota.billing.asaas.base_url' => AsaasClient::PRODUCTION_BASE_URL,
            'n1rota.billing.asaas.webhook_token' => 'token-ficticio-sem-acesso-real',
        ]);
    }
}
