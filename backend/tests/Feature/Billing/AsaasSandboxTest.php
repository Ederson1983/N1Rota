<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Gateway\Asaas\AsaasClient;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use LogicException;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Integração Asaas com a API do Asaas SIMULADA LOCALMENTE (Http::fake).
 *
 * ATENÇÃO: estes testes NÃO falam com o sandbox real do Asaas. Eles verificam
 * o adaptador (requisições montadas, autenticação e interpretação dos webhooks)
 * e as regras do N1Rota (idempotência, ordem, dupla ativação, isolamento).
 * Os formatos seguem a documentação oficial (docs.asaas.com, out/2026).
 */
final class AsaasSandboxTest extends TestCase
{
    use RefreshTestDatabase;

    private const TOKEN = 'token-de-teste-do-webhook-asaas';

    private const API = 'https://api-sandbox.asaas.com/v3';

    private User $driver;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-15 13:00:00', 'UTC'));
        config([
            'n1rota.billing.gateway' => AsaasGateway::NAME,
            'n1rota.billing.enforce' => false,
            'n1rota.billing.asaas.api_key' => 'chave-sandbox-ficticia',
            'n1rota.billing.asaas.webhook_token' => self::TOKEN,
        ]);
        $this->activeTestPlan('asaas-mensal', '29.90');
        $this->driver = $this->registerDriver();
    }

    // ---------------------------------------------------------------- cartão recorrente

    public function test_card_subscription_creates_customer_and_monthly_subscription_without_card_data(): void
    {
        $this->fakeAsaasCreation('sub_cartao', 'https://sandbox.asaas.com/i/fatura1');

        $this->subscribe('credit_card')
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.provider', 'asaas')
            ->assertJsonPath('data.payment_method', 'credit_card')
            ->assertJsonPath('data.is_simulated', true)
            ->assertJsonPath('data.checkout_url', 'https://sandbox.asaas.com/i/fatura1');

        $subscriptionId = $this->subscriptionId();
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::API.'/subscriptions'
            && $request->hasHeader('access_token', 'chave-sandbox-ficticia')
            && $request['billingType'] === 'CREDIT_CARD'
            && $request['cycle'] === 'MONTHLY'
            && (float) $request['value'] === 29.90
            && $request['nextDueDate'] === '2026-10-15'
            && $request['externalReference'] === $subscriptionId
            && ! isset($request['creditCard'], $request['creditCardHolderInfo']));
        Http::assertSent(fn (Request $request): bool => $request->url() === self::API.'/customers'
            && $request->method() === 'POST' && $request['cpfCnpj'] === '52998224725');

        // O CPF vai só ao provedor: nada dele fica gravado no N1Rota.
        $stored = $this->asTenantOf($this->driver, fn () => json_encode(DB::select('select * from billing.subscriptions'), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('52998224725', $stored);
    }

    public function test_card_confirmation_activates_once_even_when_received_arrives_later(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');

        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', id: 'evt_conf', at: '2026-10-15 10:05:00')
            ->assertOk()->assertJsonPath('data.status', 'processed');
        $this->assertSubscription('active', '2026-10-15', '2026-11-15');

        // Reentrega do mesmo evento: idempotente.
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', id: 'evt_conf', at: '2026-10-15 10:05:00')
            ->assertOk()->assertJsonPath('data.status', 'duplicate');

        // ~32 dias depois o Asaas avisa que o dinheiro do MESMO pagamento ficou disponível.
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_cartao', id: 'evt_rec', at: '2026-11-16 08:00:00')
            ->assertOk()->assertJsonPath('data.status', 'ignored');

        $this->assertSubscription('active', '2026-10-15', '2026-11-15');
        $this->assertSame(1, $this->tenantCount("select count(*) from billing.payment_transactions where status = 'succeeded'"));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'purchase'"));
        $this->assertSame(0, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'subscription_renewed'"));
    }

    public function test_card_renewal_refusal_and_cancellation(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');

        // Renovação do mês seguinte (nova cobrança, nova referência).
        $this->webhook('PAYMENT_CONFIRMED', 'pay_2', 'sub_cartao', due: '2026-11-15', at: '2026-11-15 09:00:00')
            ->assertJsonPath('data.status', 'processed');
        $this->assertSubscription('active', '2026-11-15', '2026-12-15');
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'subscription_renewed'"));

        // Cartão recusado na renovação seguinte: inadimplente (sem política de suspensão inventada).
        $this->webhook('PAYMENT_CREDIT_CARD_CAPTURE_REFUSED', 'pay_3', 'sub_cartao', due: '2026-12-15', at: '2026-12-15 20:00:00');
        $this->assertSubscription('past_due');
        $this->assertSame('Cartão recusado', $this->scalar("select failure_reason from billing.payment_transactions where provider_reference = 'pay_3'"));

        // Cancelamento: o Asaas recebe o fim da vigência (endDate) e confirma por webhook.
        Http::fake([self::API.'/subscriptions/sub_cartao' => Http::response(['id' => 'sub_cartao'])]);
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::API.'/subscriptions/sub_cartao' && is_string($request['endDate']));

        $this->webhookSubscription('SUBSCRIPTION_DELETED', 'sub_cartao', at: '2026-12-16 10:00:00')->assertOk();
        $this->assertSubscription('canceled');
    }

    public function test_refusal_before_first_payment_keeps_subscription_pending(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');

        $this->webhook('PAYMENT_CREDIT_CARD_CAPTURE_REFUSED', 'pay_1', 'sub_cartao')->assertOk();

        $this->assertSubscription('pending');
        $this->assertSame('failed', $this->scalar("select status from billing.payment_transactions where provider_reference = 'pay_1'"));
    }

    // ---------------------------------------------------------------- Pix mensal manual

    public function test_pix_charge_is_not_payment_until_received(): void
    {
        $this->subscribeWith('pix', 'sub_pix');

        $this->webhook('PAYMENT_CREATED', 'pay_1', 'sub_pix', billingType: 'PIX')->assertJsonPath('data.status', 'processed');
        $this->assertSubscription('pending');
        $this->assertSame('pending', $this->scalar("select status from billing.payment_transactions where provider_reference = 'pay_1'"));

        // QR Code / copia e cola da cobrança pendente: gerar o código não é pagar.
        Http::fake([self::API.'/payments/pay_1/pixQrCode' => Http::response([
            'encodedImage' => 'aW1hZ2Vt', 'payload' => '00020101021226...6304ABCD', 'expirationDate' => '2027-10-15 23:59:59',
        ])]);
        $this->actingAsDriver($this->driver)->getJson('/api/v1/billing/subscription/pix')
            ->assertOk()
            ->assertJsonPath('data.amount', '29.90')
            ->assertJsonPath('data.payload', '00020101021226...6304ABCD')
            ->assertJsonPath('data.encoded_image', 'aW1hZ2Vt');
        $this->assertSubscription('pending');

        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 11:00:00');
        $this->assertSubscription('active', '2026-10-15', '2026-11-15');
    }

    public function test_pix_overdue_then_new_monthly_charge_paid(): void
    {
        $this->subscribeWith('pix', 'sub_pix');
        $this->webhook('PAYMENT_CREATED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 10:00:00');
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 11:00:00');

        // Mensalidade de novembro gerada e não paga até o vencimento.
        $this->webhook('PAYMENT_CREATED', 'pay_2', 'sub_pix', billingType: 'PIX', due: '2026-11-15', at: '2026-10-20 10:00:00');
        $this->webhook('PAYMENT_OVERDUE', 'pay_2', 'sub_pix', billingType: 'PIX', due: '2026-11-15', at: '2026-11-16 03:00:00');
        $this->assertSubscription('past_due');
        $this->assertSame('Cobrança vencida sem pagamento', $this->scalar("select failure_reason from billing.payment_transactions where provider_reference = 'pay_2'"));

        // Pago com atraso: volta a ativa e a vigência avança um ciclo a partir do vencimento.
        $this->webhook('PAYMENT_RECEIVED', 'pay_2', 'sub_pix', billingType: 'PIX', due: '2026-11-15', at: '2026-11-18 09:00:00');
        $this->assertSubscription('active', '2026-11-15', '2026-12-15');
        $this->assertSame(2, $this->tenantCount("select count(*) from billing.payment_transactions where status = 'succeeded'"));
    }

    // ---------------------------------------------------------------- segurança e consistência

    public function test_webhook_without_valid_token_is_rejected_and_nothing_is_recorded(): void
    {
        $this->subscribeWith('pix', 'sub_pix');

        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', token: 'token-errado')->assertUnauthorized();
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', token: '')->assertUnauthorized();

        $this->assertSame(0, (int) DB::scalar('select count(*) from billing.payment_events'));
        $this->assertSubscription('pending');
    }

    public function test_events_not_used_or_without_subscription_are_acknowledged_without_effect(): void
    {
        $this->subscribeWith('pix', 'sub_pix');

        $this->webhook('PAYMENT_CHECKOUT_VIEWED', 'pay_1', 'sub_pix')->assertOk()->assertJsonPath('data.status', 'ignored');
        $this->webhook('PAYMENT_RECEIVED', 'pay_avulso', null)->assertOk()->assertJsonPath('data.status', 'ignored');

        $this->assertSame(0, (int) DB::scalar('select count(*) from billing.payment_events'));
        $this->assertSubscription('pending');
    }

    public function test_older_event_arriving_late_does_not_undo_newer_state(): void
    {
        $this->subscribeWith('pix', 'sub_pix');
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 11:00:00');
        $this->webhook('PAYMENT_RECEIVED', 'pay_2', 'sub_pix', billingType: 'PIX', due: '2026-11-15', at: '2026-11-15 09:00:00');

        // Vencimento antigo (pay_2 já estava pago) chega fora de ordem.
        $this->webhook('PAYMENT_OVERDUE', 'pay_old', 'sub_pix', billingType: 'PIX', due: '2026-11-14', at: '2026-11-14 03:00:00')
            ->assertOk()->assertJsonPath('data.status', 'ignored');

        $this->assertSubscription('active', '2026-11-15', '2026-12-15');
    }

    public function test_webhook_only_touches_the_subscription_of_its_own_tenant(): void
    {
        $this->subscribeWith('pix', 'sub_pix');
        $other = $this->registerDriver();

        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', billingType: 'PIX');
        $this->assertSubscription('active');

        // O outro motorista não tem assinatura nem acesso ao código Pix desta.
        $this->actingAsDriver($other)->getJson('/api/v1/billing/subscription')->assertJsonPath('data.subscription', null);
        $this->actingAsDriver($other)->getJson('/api/v1/billing/subscription/pix')->assertNotFound();
        $this->asTenantOf($other, fn () => $this->assertSame(0, (int) DB::scalar('select count(*) from billing.payment_transactions')));

        // Referência desconhecida (ex.: de outra conta Asaas): ignorada, nada muda.
        $this->webhook('PAYMENT_RECEIVED', 'pay_x', 'sub_de_outra_conta')->assertOk()->assertJsonPath('data.status', 'ignored');
    }

    public function test_communication_failure_creates_nothing_and_charges_nothing(): void
    {
        Http::fake([
            self::API.'/customers*' => Http::sequence()
                ->push(['data' => []])
                ->push(['id' => 'cus_1']),
            self::API.'/subscriptions' => fn () => throw new ConnectionException('timeout'),
        ]);

        $this->subscribe('credit_card')->assertStatus(502)->assertJsonPath('error.code', 'provider_error');

        $this->asTenantOf($this->driver, fn () => $this->assertSame(0, (int) DB::scalar('select count(*) from billing.subscriptions')));
    }

    public function test_different_payment_method_registered_by_asaas_is_undone_and_refused(): void
    {
        // Visto no sandbox real: conta sem chave Pix registrou PIX como BOLETO.
        Http::fake([
            self::API.'/customers*' => Http::sequence()->push(['data' => []])->push(['id' => 'cus_1']),
            self::API.'/subscriptions' => Http::response(['id' => 'sub_boleto', 'status' => 'ACTIVE', 'billingType' => 'BOLETO']),
            self::API.'/subscriptions/sub_boleto' => Http::response(['deleted' => true, 'id' => 'sub_boleto']),
        ]);

        $this->subscribe('pix')->assertStatus(502)->assertJsonPath('error.code', 'provider_error');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::API.'/subscriptions/sub_boleto');
        $this->asTenantOf($this->driver, fn () => $this->assertSame(0, (int) DB::scalar('select count(*) from billing.subscriptions')));
    }

    public function test_document_and_payment_method_are_required_for_asaas(): void
    {
        Http::fake();

        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', [
            'plan_code' => 'asaas-mensal', 'accept_terms' => true,
        ])->assertUnprocessable()->assertJsonValidationErrorFor('payment_method', 'error.fields')
            ->assertJsonValidationErrorFor('document', 'error.fields');

        $this->subscribe('pix', document: '123')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_only_the_sandbox_and_only_outside_production(): void
    {
        $this->expectException(LogicException::class);
        new AsaasClient('chave', 'https://api.asaas.com');
    }

    public function test_gateway_refuses_to_exist_in_production(): void
    {
        $this->expectException(LogicException::class);
        new AsaasGateway(new AsaasClient('chave'), self::TOKEN, 'production');
    }

    public function test_webhook_for_inactive_provider_is_refused(): void
    {
        config(['n1rota.billing.gateway' => null]);

        $this->postJson('/api/v1/billing/webhooks/asaas', ['id' => 'evt_1', 'event' => 'PAYMENT_RECEIVED'], ['asaas-access-token' => self::TOKEN])
            ->assertNotFound();
    }

    // ---------------------------------------------------------------- apoio

    private function fakeAsaasCreation(string $subscriptionRef, ?string $invoiceUrl = null): void
    {
        Http::fake([
            self::API.'/customers*' => Http::sequence()
                ->push(['data' => []])
                ->push(['id' => 'cus_1']),
            // Como a API real, devolve a forma de pagamento registrada (aqui, a pedida).
            self::API.'/subscriptions' => fn (Request $request) => Http::response([
                'id' => $subscriptionRef, 'status' => 'ACTIVE', 'billingType' => $request['billingType'],
            ]),
            self::API."/subscriptions/{$subscriptionRef}/payments" => Http::response([
                'data' => $invoiceUrl === null ? [] : [['id' => 'pay_1', 'invoiceUrl' => $invoiceUrl, 'status' => 'PENDING']],
            ]),
        ]);
    }

    private function subscribeWith(string $method, string $subscriptionRef): void
    {
        $this->fakeAsaasCreation($subscriptionRef);
        $this->subscribe($method)->assertCreated();
    }

    private function subscribe(string $method, string $document = '52998224725'): TestResponse
    {
        return $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription', [
            'plan_code' => 'asaas-mensal', 'accept_terms' => true, 'payment_method' => $method, 'document' => $document,
        ]);
    }

    private function webhook(
        string $event,
        string $paymentId,
        ?string $subscriptionRef,
        ?string $id = null,
        ?string $at = null,
        string $due = '2026-10-15',
        string $billingType = 'CREDIT_CARD',
        string $token = self::TOKEN,
    ): TestResponse {
        return $this->postJson('/api/v1/billing/webhooks/asaas', [
            'id' => $id ?? 'evt_'.bin2hex(random_bytes(6)),
            'event' => $event,
            'dateCreated' => $at ?? '2026-10-15 10:00:00',
            'payment' => [
                'object' => 'payment',
                'id' => $paymentId,
                'subscription' => $subscriptionRef,
                'value' => 29.9,
                'billingType' => $billingType,
                'dueDate' => $due,
            ],
        ], $token === '' ? [] : ['asaas-access-token' => $token]);
    }

    private function webhookSubscription(string $event, string $subscriptionRef, string $at): TestResponse
    {
        return $this->postJson('/api/v1/billing/webhooks/asaas', [
            'id' => 'evt_'.bin2hex(random_bytes(6)),
            'event' => $event,
            'dateCreated' => $at,
            'subscription' => ['object' => 'subscription', 'id' => $subscriptionRef, 'deleted' => true],
        ], ['asaas-access-token' => self::TOKEN]);
    }

    private function assertSubscription(string $status, ?string $periodStart = null, ?string $periodEnd = null): void
    {
        $row = $this->asTenantOf($this->driver, fn () => DB::selectOne('select status, current_period_start, current_period_end from billing.subscriptions'));
        $this->assertSame($status, $row->status);
        if ($periodStart !== null) {
            $this->assertSame($periodStart, CarbonImmutable::parse($row->current_period_start)->setTimezone('America/Sao_Paulo')->toDateString());
            $this->assertSame($periodEnd, CarbonImmutable::parse($row->current_period_end)->setTimezone('America/Sao_Paulo')->toDateString());
        }
    }

    private function subscriptionId(): string
    {
        return $this->asTenantOf($this->driver, fn () => (string) DB::scalar('select id from billing.subscriptions'));
    }

    private function tenantCount(string $sql): int
    {
        return $this->asTenantOf($this->driver, fn () => (int) DB::scalar($sql));
    }

    private function scalar(string $sql): mixed
    {
        return $this->asTenantOf($this->driver, fn () => DB::scalar($sql));
    }
}
