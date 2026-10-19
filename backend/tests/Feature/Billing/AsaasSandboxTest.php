<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Gateway\Asaas\AsaasClient;
use App\Domain\Billing\Gateway\Asaas\AsaasGateway;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\Reconciliation;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Integração Asaas com a API do Asaas SIMULADA LOCALMENTE (Http::fake).
 *
 * ATENÇÃO: estes testes NÃO falam com o sandbox real do Asaas. Eles verificam
 * o adaptador (requisições montadas, autenticação e interpretação dos webhooks)
 * e as regras do N1Rota (idempotência, ordem, dupla ativação, isolamento).
 * Os formatos seguem a documentação oficial (docs.asaas.com, out/2026) e o que
 * foi observado no sandbox real. Requisição não simulada falha o teste
 * (preventStrayRequests): nada sai para a rede.
 */
final class AsaasSandboxTest extends TestCase
{
    use RefreshTestDatabase;

    private const TOKEN = 'token-de-teste-do-webhook-asaas';

    private const API = 'https://api-sandbox.asaas.com/v3';

    private User $driver;

    /** @var array<string, mixed> respostas da API simulada por "MÉTODO /caminho" (sem query string) */
    private array $routes = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->route($request));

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

        // Cancelamento em atraso (sem período pago a preservar): removida já no Asaas.
        $this->routes['DELETE /subscriptions/sub_cartao'] = ['deleted' => true, 'id' => 'sub_cartao'];
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])
            ->assertOk()->assertJsonPath('data.outcome', 'canceled');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::API.'/subscriptions/sub_cartao');
        $this->assertSubscription('canceled');

        // O aviso de remoção do Asaas chega depois: já cancelada, nada muda.
        $this->webhookSubscription('SUBSCRIPTION_DELETED', 'sub_cartao', at: '2026-12-16 10:00:00')->assertOk();
        $this->assertSubscription('canceled');
    }

    public function test_scheduled_cancellation_removes_the_already_generated_renewal_and_can_be_undone(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');

        // Visto no sandbox: a renovação (vencimento 15/11) já existe \40 dias antes, e o
        // endDate sozinho não a remove. Sem isso, o cartão seria cobrado no dia do fim.
        $this->routes['PUT /subscriptions/sub_cartao'] = fn (Request $request) => ['id' => 'sub_cartao', 'endDate' => $request['endDate']];
        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => [
            ['id' => 'pay_1', 'status' => 'CONFIRMED', 'dueDate' => '2026-10-15'],
            ['id' => 'pay_2', 'status' => 'PENDING', 'dueDate' => '2026-11-15'],
        ]];
        $this->routes['DELETE /payments/pay_2'] = ['deleted' => true, 'id' => 'pay_2'];

        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])
            ->assertOk()->assertJsonPath('data.outcome', 'scheduled');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::API.'/subscriptions/sub_cartao' && $request['endDate'] === '2026-11-14');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::API.'/payments/pay_2');
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_contains($request->url(), 'pay_1'));
        $this->assertSubscription('active', '2026-10-15', '2026-11-15');

        // A exclusão da renovação chega por webhook: a cobrança fica cancelada, nunca paga.
        $this->webhook('PAYMENT_CREATED', 'pay_2', 'sub_cartao', due: '2026-11-15', at: '2026-10-15 10:06:00');
        $this->webhook('PAYMENT_DELETED', 'pay_2', 'sub_cartao', due: '2026-11-15', at: '2026-10-15 13:00:01')->assertOk();
        $this->assertSame('canceled', $this->scalar("select status from billing.payment_transactions where provider_reference = 'pay_2'"));
        $this->assertSubscription('active');

        // Desfazer: sem data de término e com o próximo vencimento no fim da vigência paga.
        $this->actingAsDriver($this->driver)->deleteJson('/api/v1/billing/subscription/cancellation')->assertOk();
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::API.'/subscriptions/sub_cartao'
            && $request->data()['endDate'] === null && $request['nextDueDate'] === '2026-11-15');
    }

    public function test_scheduled_cancellation_is_finalized_by_the_scheduler_at_the_end_date(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');
        $this->routes['PUT /subscriptions/sub_cartao'] = ['id' => 'sub_cartao'];
        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => []];
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])->assertOk();

        $this->artisan('n1rota:billing:maintain')->assertSuccessful();
        $this->assertSubscription('active');

        // Fim da vigência (15/11 00h de Brasília): removida no Asaas e encerrada aqui.
        $this->routes['DELETE /subscriptions/sub_cartao'] = ['deleted' => true, 'id' => 'sub_cartao'];
        $this->travelTo(CarbonImmutable::parse('2026-11-15 03:30:00', 'UTC'));
        $this->artisan('n1rota:billing:maintain')->assertSuccessful();

        $this->assertSubscription('canceled');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && $request->url() === self::API.'/subscriptions/sub_cartao');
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
        config(['n1rota.billing.gateway' => '', 'n1rota.billing.charges_enabled' => false]);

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

    public function test_communication_failure_creates_nothing_and_post_is_never_repeated(): void
    {
        $this->fakeAsaasCreation('sub_x');
        $posts = 0;
        $this->routes['POST /subscriptions'] = function () use (&$posts) {
            $posts++;
            throw new ConnectionException('timeout');
        };

        $this->subscribe('credit_card')->assertStatus(502)->assertJsonPath('error.code', 'provider_error');

        $this->asTenantOf($this->driver, fn () => $this->assertSame(0, (int) DB::scalar('select count(*) from billing.subscriptions')));
        $this->assertSame(1, $posts, 'POST de assinatura nunca é repetido automaticamente');
    }

    public function test_retry_after_lost_response_reuses_the_subscription_created_in_asaas(): void
    {
        // 1ª tentativa: o Asaas cria a assinatura, mas a resposta se perde (timeout).
        $this->fakeAsaasCreation('sub_orfa', 'https://sandbox.asaas.com/i/fatura1');
        $lost = null;
        $this->routes['POST /subscriptions'] = function (Request $request) use (&$lost) {
            $lost = $request['externalReference'];
            throw new ConnectionException('timeout');
        };
        $this->subscribe('credit_card')->assertStatus(502);
        $this->assertNotNull($lost);

        // 2ª tentativa: a assinatura órfã (referência que não existe no N1Rota) é reaproveitada.
        $this->routes['GET /customers'] = ['data' => [['id' => 'cus_1', 'cpfCnpj' => '52998224725']]];
        $this->routes['GET /subscriptions'] = ['data' => [['id' => 'sub_orfa', 'status' => 'ACTIVE', 'billingType' => 'CREDIT_CARD', 'externalReference' => $lost]]];
        $this->routes['PUT /subscriptions/sub_orfa'] = fn (Request $request) => ['id' => 'sub_orfa', 'status' => 'ACTIVE', 'billingType' => 'CREDIT_CARD', 'externalReference' => $request['externalReference']];
        $this->routes['POST /subscriptions'] = fn () => $this->fail('Não pode criar outra assinatura no Asaas.');

        $this->subscribe('credit_card')->assertCreated()->assertJsonPath('data.checkout_url', 'https://sandbox.asaas.com/i/fatura1');

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
            && $request->url() === self::API.'/subscriptions/sub_orfa' && $request['externalReference'] === $this->subscriptionId());
        $this->assertSame('sub_orfa', $this->scalar('select provider_subscription_ref from billing.subscriptions'));
        // Um só cliente no Asaas (reaproveitado pelo tenant).
        $this->assertSame(1, Http::recorded(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === self::API.'/customers')->count());
    }

    public function test_resubmitting_a_pending_contract_returns_the_same_charge(): void
    {
        $this->subscribeWith('pix', 'sub_pix');
        $this->routes['GET /subscriptions/sub_pix/payments'] = ['data' => [['id' => 'pay_1', 'status' => 'PENDING', 'dueDate' => '2026-10-15', 'invoiceUrl' => 'https://sandbox.asaas.com/i/pix1']]];
        $this->routes['POST /subscriptions'] = fn () => $this->fail('Reenvio não pode criar outra assinatura.');

        $this->subscribe('pix')->assertCreated()->assertJsonPath('data.checkout_url', 'https://sandbox.asaas.com/i/pix1');

        // Mudou de ideia antes de pagar: a MESMA cobrança passa para cartão.
        $this->routes['PUT /subscriptions/sub_pix'] = fn (Request $request) => ['id' => 'sub_pix', 'billingType' => $request['billingType']];
        $this->subscribe('credit_card')->assertCreated()->assertJsonPath('data.payment_method', 'credit_card');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request->url() === self::API.'/subscriptions/sub_pix'
            && $request['billingType'] === 'CREDIT_CARD' && $request['updatePendingPayments'] === true);
        $this->assertSame(1, $this->tenantCount('select count(*) from billing.subscriptions'));
    }

    public function test_payment_method_change_applies_to_the_next_charge_without_extra_charge(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');
        $this->routes['PUT /subscriptions/sub_cartao'] = fn (Request $request) => ['id' => 'sub_cartao', 'billingType' => $request['billingType']];

        $this->actingAsDriver($this->driver)->putJson('/api/v1/billing/subscription/payment-method', ['payment_method' => 'pix', 'confirm' => true])
            ->assertOk()
            ->assertJsonPath('data.payment_method', 'pix')
            ->assertJsonPath('data.checkout_url', null);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['billingType'] === 'PIX' && $request['updatePendingPayments'] === true);
        Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_contains($request->url(), '/payments'));
        $this->assertSubscription('active', '2026-10-15', '2026-11-15');

        // De volta ao cartão: a fatura da próxima cobrança, onde o titular informa o cartão.
        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => [['id' => 'pay_2', 'status' => 'PENDING', 'dueDate' => '2026-11-15', 'invoiceUrl' => 'https://sandbox.asaas.com/i/pay2']]];
        $this->actingAsDriver($this->driver)->putJson('/api/v1/billing/subscription/payment-method', ['payment_method' => 'credit_card', 'confirm' => true])
            ->assertOk()->assertJsonPath('data.checkout_url', 'https://sandbox.asaas.com/i/pay2');

        // Mesma forma: conflito, nada enviado.
        $this->actingAsDriver($this->driver)->putJson('/api/v1/billing/subscription/payment-method', ['payment_method' => 'credit_card', 'confirm' => true])
            ->assertConflict();
    }

    public function test_payment_method_change_refused_by_asaas_is_rolled_back(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');
        // Conta sem chave Pix: o Asaas registra outra forma.
        $this->routes['PUT /subscriptions/sub_cartao'] = fn (Request $request) => ['id' => 'sub_cartao', 'billingType' => $request['billingType'] === 'PIX' ? 'BOLETO' : $request['billingType']];

        $this->actingAsDriver($this->driver)->putJson('/api/v1/billing/subscription/payment-method', ['payment_method' => 'pix', 'confirm' => true])
            ->assertStatus(502);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && $request['billingType'] === 'CREDIT_CARD');
        $this->assertSame('credit_card', $this->scalar('select payment_method from billing.subscriptions'));
    }

    public function test_out_of_order_payment_events_never_lose_a_confirmed_payment(): void
    {
        $this->subscribeWith('pix', 'sub_pix');

        // A cobrança do mês seguinte é criada (evento mais novo) antes de chegar a confirmação do 1º mês.
        $this->webhook('PAYMENT_CREATED', 'pay_2', 'sub_pix', billingType: 'PIX', due: '2026-11-15', at: '2026-10-15 12:00:00');
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 11:00:00')
            ->assertJsonPath('data.status', 'processed');
        $this->assertSubscription('active', '2026-10-15', '2026-11-15');

        // "Criada" atrasada de uma cobrança já paga não a rebaixa para pendente.
        $this->webhook('PAYMENT_CREATED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 10:00:00');
        $this->assertSame('succeeded', $this->scalar("select status from billing.payment_transactions where provider_reference = 'pay_1'"));
    }

    public function test_reconciliation_compares_with_the_provider_statement(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');
        $this->routes['PUT /subscriptions/sub_cartao'] = ['id' => 'sub_cartao'];
        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => []];
        $this->actingAsDriver($this->driver)->postJson('/api/v1/billing/subscription/cancellation', ['confirm' => true])->assertOk();

        // Extrato do Asaas: um pagamento confirmado sem webhook recebido e uma renovação em aberto após o fim.
        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => [
            ['id' => 'pay_1', 'status' => 'CONFIRMED', 'dueDate' => '2026-10-15'],
            ['id' => 'pay_perdido', 'status' => 'RECEIVED', 'dueDate' => '2026-10-16'],
            ['id' => 'pay_2', 'status' => 'PENDING', 'dueDate' => '2026-11-15'],
        ]];

        $codes = array_column(app(Reconciliation::class)->run(true, withProvider: true), 'detail', 'code');

        $this->assertStringContainsString('pay_perdido', $codes['provider_payment_missing']);
        $this->assertStringContainsString('pay_2', $codes['provider_charge_after_cancel']);
        $this->assertArrayNotHasKey('provider_payment_missing', array_column(app(Reconciliation::class)->run(true), 'detail', 'code'));
    }

    public function test_reconciliation_flags_a_renewal_not_generated_by_the_provider(): void
    {
        $this->subscribeWith('credit_card', 'sub_cartao');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_cartao', at: '2026-10-15 10:05:00');

        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => [['id' => 'pay_1', 'status' => 'CONFIRMED', 'dueDate' => '2026-10-15']]];
        $codes = array_column(app(Reconciliation::class)->run(true, withProvider: true), 'detail', 'code');
        $this->assertStringContainsString('15/11/2026', $codes['provider_renewal_missing']);

        $this->routes['GET /subscriptions/sub_cartao/payments'] = ['data' => [
            ['id' => 'pay_1', 'status' => 'CONFIRMED', 'dueDate' => '2026-10-15'],
            ['id' => 'pay_2', 'status' => 'PENDING', 'dueDate' => '2026-11-15'],
        ]];
        $this->assertArrayNotHasKey('provider_renewal_missing', array_column(app(Reconciliation::class)->run(true, withProvider: true), 'detail', 'code'));
    }

    public function test_pix_renewal_charge_is_announced_to_the_owner(): void
    {
        Notification::fake();
        $this->subscribeWith('pix', 'sub_pix');
        $this->webhook('PAYMENT_CREATED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 10:00:00');
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_pix', billingType: 'PIX', at: '2026-10-15 11:00:00');
        Notification::assertNotSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->kind === SubscriptionUpdateNotification::PIX_CHARGE);

        $this->webhook('PAYMENT_CREATED', 'pay_2', 'sub_pix', billingType: 'PIX', due: '2026-11-15', at: '2026-10-20 10:00:00');
        Notification::assertSentTo($this->driver, SubscriptionUpdateNotification::class, fn ($notification): bool => $notification->kind === SubscriptionUpdateNotification::PIX_CHARGE);
    }

    public function test_different_payment_method_registered_by_asaas_is_undone_and_refused(): void
    {
        // Visto no sandbox real: conta sem chave Pix registrou PIX como BOLETO.
        $this->fakeAsaasCreation('sub_boleto');
        $this->routes['POST /subscriptions'] = ['id' => 'sub_boleto', 'status' => 'ACTIVE', 'billingType' => 'BOLETO'];
        $this->routes['DELETE /subscriptions/sub_boleto'] = ['deleted' => true, 'id' => 'sub_boleto'];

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

    public function test_only_the_sandbox_outside_production(): void
    {
        $this->expectException(LogicException::class);
        new AsaasClient('chave', 'https://api.asaas.com');
    }

    public function test_production_key_is_refused_outside_production(): void
    {
        $this->expectException(LogicException::class);
        new AsaasClient('$aact_prod_chave-ficticia', AsaasClient::SANDBOX_BASE_URL);
    }

    public function test_sandbox_key_or_address_is_refused_in_production(): void
    {
        try {
            new AsaasClient('$aact_hmlg_chave-ficticia', AsaasClient::PRODUCTION_BASE_URL, production: true);
            $this->fail('Chave do sandbox aceita em produção.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        new AsaasClient('$aact_prod_chave-ficticia', AsaasClient::SANDBOX_BASE_URL, production: true);
    }

    public function test_gateway_pairs_environment_and_account(): void
    {
        $production = new AsaasGateway(new AsaasClient('$aact_prod_chave-ficticia', AsaasClient::PRODUCTION_BASE_URL, production: true), self::TOKEN, 'production');
        $this->assertFalse($production->isSimulated(), 'conta real: cobranças reais');
        $this->assertTrue((new AsaasGateway(new AsaasClient('chave'), self::TOKEN, 'testing'))->isSimulated());

        try {
            new AsaasGateway(new AsaasClient('chave'), self::TOKEN, 'production');
            $this->fail('Sandbox aceito em produção.');
        } catch (LogicException) {
        }

        $this->expectException(LogicException::class);
        new AsaasGateway(new AsaasClient('$aact_prod_chave-ficticia', AsaasClient::PRODUCTION_BASE_URL, production: true), self::TOKEN, 'local');
    }

    public function test_webhook_with_commercial_gateway_disabled_is_processed_idempotently(): void
    {
        $this->subscribeWith('credit_card', 'sub_webhook');
        $sent = Http::recorded()->count();
        config(['n1rota.billing.gateway' => '', 'n1rota.billing.charges_enabled' => false]);

        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_webhook', id: 'evt_confirmed')->assertOk()->assertJsonPath('data.status', 'processed');
        $this->webhook('PAYMENT_CONFIRMED', 'pay_1', 'sub_webhook', id: 'evt_confirmed')->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->webhook('PAYMENT_RECEIVED', 'pay_1', 'sub_webhook', id: 'evt_received')->assertOk()->assertJsonPath('data.status', 'ignored');
        $this->webhook('PAYMENT_OVERDUE', 'pay_old', 'sub_webhook', id: 'evt_old', due: '2026-10-14', at: '2026-10-14 03:00:00')
            ->assertOk()->assertJsonPath('data.status', 'ignored');

        $this->assertSubscription('active', '2026-10-15', '2026-11-15');
        $this->assertSame(1, $this->tenantCount("select count(*) from billing.payment_transactions where status = 'succeeded'"));
        $this->assertSame(1, $this->tenantCount("select count(*) from billing.subscription_events where source = 'provider'"));
        $this->assertSame(1, (int) DB::scalar("select count(*) from sales.funnel_events where event_name = 'purchase'"));
        Http::assertSentCount($sent);
    }

    public function test_unknown_subscription_is_acknowledged_when_commercial_gateway_is_disabled(): void
    {
        config(['n1rota.billing.gateway' => '', 'n1rota.billing.charges_enabled' => false]);

        $this->webhook('PAYMENT_RECEIVED', 'pay_unknown', 'sub_unknown', id: 'evt_unknown')->assertOk()->assertJsonPath('data.status', 'ignored');
        $this->webhook('PAYMENT_RECEIVED', 'pay_unknown', 'sub_unknown', id: 'evt_unknown')->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->assertSame(0, $this->tenantCount('select count(*) from billing.subscriptions'));
        $this->assertSame(0, $this->tenantCount('select count(*) from billing.payment_transactions'));
        Http::assertNothingSent();
    }

    /** @return iterable<string, array{string, string|null, string}> */
    public static function supportedWebhookEvents(): iterable
    {
        yield 'PAYMENT_CREATED' => ['payment_pending', 'pending', 'pending'];
        yield 'PAYMENT_CONFIRMED' => ['payment_succeeded', 'succeeded', 'active'];
        yield 'PAYMENT_RECEIVED' => ['payment_succeeded', 'succeeded', 'active'];
        yield 'PAYMENT_OVERDUE' => ['payment_failed', 'failed', 'pending'];
        yield 'PAYMENT_CREDIT_CARD_CAPTURE_REFUSED' => ['payment_failed', 'failed', 'pending'];
        yield 'PAYMENT_REPROVED_BY_RISK_ANALYSIS' => ['payment_failed', 'failed', 'pending'];
        yield 'PAYMENT_REFUNDED' => ['payment_refunded', 'refunded', 'pending'];
        yield 'PAYMENT_DELETED' => ['payment_canceled', 'canceled', 'pending'];
        yield 'PAYMENT_RESTORED' => ['payment_pending', 'pending', 'pending'];
        yield 'SUBSCRIPTION_DELETED' => ['subscription_canceled', null, 'canceled'];
        yield 'SUBSCRIPTION_INACTIVATED' => ['subscription_canceled', null, 'canceled'];
    }

    #[DataProvider('supportedWebhookEvents')]
    public function test_supported_events_are_processed_without_enabling_sales(string $normalized, ?string $paymentStatus, string $subscriptionStatus): void
    {
        $this->subscribeWith('pix', 'sub_matrix');
        $sent = Http::recorded()->count();
        config(['n1rota.billing.gateway' => '', 'n1rota.billing.charges_enabled' => false]);
        $event = $this->dataName();
        $payload = ['id' => 'evt_matrix', 'event' => $event, 'dateCreated' => '2026-10-15 10:00:00'];
        if (str_starts_with($event, 'SUBSCRIPTION_')) {
            $payload['subscription'] = ['id' => 'sub_matrix'];
        } else {
            $payload['payment'] = ['id' => 'pay_matrix', 'subscription' => 'sub_matrix', 'value' => 29.90, 'dueDate' => '2026-10-15'];
        }

        $this->postJson('/api/v1/billing/webhooks/asaas', $payload, ['asaas-access-token' => self::TOKEN])->assertOk()->assertJsonPath('data.status', 'processed');
        $this->postJson('/api/v1/billing/webhooks/asaas', $payload, ['asaas-access-token' => self::TOKEN])->assertOk()->assertJsonPath('data.status', 'duplicate');
        $this->assertSame($normalized, DB::table('billing.payment_events')->where('external_event_id', 'evt_matrix')->value('event_type'));
        $this->assertSubscription($subscriptionStatus);
        $this->asTenantOf($this->driver, function () use ($paymentStatus): void {
            $this->assertSame($paymentStatus, DB::table('billing.payment_transactions')->where('provider_reference', 'pay_matrix')->value('status'));
            $this->assertSame($paymentStatus === null ? 0 : 1, DB::table('billing.payment_transactions')->count());
        });
        Http::assertSentCount($sent);
    }

    // ---------------------------------------------------------------- apoio

    /** API simulada: rota "MÉTODO /caminho" → resposta (array, callable ou exceção); sem rota, segue para os demais fakes. */
    private function route(Request $request): mixed
    {
        $path = substr((string) parse_url($request->url(), PHP_URL_PATH), strlen('/v3'));
        $handler = $this->routes[$request->method().' '.$path] ?? null;
        if ($handler === null) {
            return null;
        }

        $result = is_callable($handler) ? $handler($request) : $handler;

        return is_array($result) ? Http::response($result) : $result;
    }

    private function fakeAsaasCreation(string $subscriptionRef, ?string $invoiceUrl = null): void
    {
        $this->routes = [
            'GET /customers' => ['data' => []],
            'POST /customers' => ['id' => 'cus_1'],
            'GET /subscriptions' => ['data' => []],
            // Como a API real, devolve a forma de pagamento registrada (aqui, a pedida).
            'POST /subscriptions' => fn (Request $request) => [
                'id' => $subscriptionRef, 'status' => 'ACTIVE', 'billingType' => $request['billingType'], 'externalReference' => $request['externalReference'],
            ],
            "GET /subscriptions/{$subscriptionRef}/payments" => [
                'data' => $invoiceUrl === null ? [] : [['id' => 'pay_1', 'invoiceUrl' => $invoiceUrl, 'status' => 'PENDING', 'dueDate' => '2026-10-15']],
            ],
        ];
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
