<?php

namespace Tests\Feature\Legal;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Legal\ContractingDocuments;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Documentos da contratação: minutas carregadas só como rascunho, bloqueio
 * da contratação com provedor real sem os três documentos publicados, e
 * aceite no app gravado com o contrato vinculado à assinatura.
 */
final class ContractingDocumentsTest extends TestCase
{
    use RefreshTestDatabase;

    private AdminUser $owner;

    protected function setUp(): void
    {
        parent::setUp();

        config(['n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.billing.simulated_webhook_secret' => 'segredo']);
        $this->owner = AdminUser::create(['name' => 'Olga', 'email' => 'olga@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Owner]);
    }

    public function test_legal_drafts_are_loaded_as_drafts_only_and_idempotently(): void
    {
        $this->artisan('n1rota:legal:draft')->expectsOutputToContain('rascunho v1 criado')->assertSuccessful();
        $this->artisan('n1rota:legal:draft')->expectsOutputToContain('já carregado')->assertSuccessful();

        $this->assertSame(3, DB::table('legal.documents')->count());
        $this->assertSame(['draft'], DB::table('legal.documents')->distinct()->pluck('status')->all());
        $this->assertStringContainsString('MINUTA', (string) DB::table('legal.documents')->where('type', 'subscription_contract')->value('body'));
        $this->getJson('/api/v1/legal/documents/terms_of_use')->assertNotFound();
    }

    public function test_real_gateway_requires_all_three_documents_published(): void
    {
        $real = Mockery::mock(PaymentGateway::class);
        $real->shouldReceive('isSimulated')->andReturn(false);
        $simulated = Mockery::mock(PaymentGateway::class);
        $simulated->shouldReceive('isSimulated')->andReturn(true);
        $documents = app(ContractingDocuments::class);

        $this->publish('terms_of_use');
        $this->publish('privacy_policy');
        $this->assertSame(['subscription_contract'], $documents->missing());
        $documents->ensureReadyFor($simulated);

        try {
            $documents->ensureReadyFor($real);
            $this->fail('Contratação real liberada sem o contrato publicado.');
        } catch (ApiProblem $problem) {
            $this->assertSame(503, $problem->status);
            $this->assertSame('legal_documents_missing', $problem->errorCode);
        }

        $this->publish('subscription_contract');
        $this->assertSame([], $documents->missing());
        $documents->ensureReadyFor($real);
    }

    public function test_in_app_subscription_records_acceptance_and_links_the_contract(): void
    {
        $this->activeTestPlan('aceite-mensal', '29.90');
        foreach (ContractingDocuments::REQUIRED as $type) {
            $this->publish($type);
        }
        $driver = $this->registerDriver(email: 'aceite@exemplo.com');

        $this->actingAsDriver($driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'aceite-mensal'])
            ->assertUnprocessable();
        $this->actingAsDriver($driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'aceite-mensal', 'accept_terms' => true])
            ->assertCreated();

        $this->assertSame(3, DB::table('legal.acceptances')->where('user_id', $driver->id)->where('context', 'in_app')->count());
        $contract = DB::table('legal.documents')->where('type', 'subscription_contract')->sole();
        $linked = $this->asTenantOf($driver, fn () => DB::table('billing.subscriptions')->select('contract_document_id', 'contract_body_hash')->sole());
        $this->assertSame($contract->id, $linked->contract_document_id);
        $this->assertSame($contract->body_hash, $linked->contract_body_hash);
    }

    private function publish(string $type): void
    {
        $admin = $this->fromSpa()->actingAs($this->owner, 'admin');
        $id = $admin->postJson('/api/v1/admin/legal-documents', [
            'type' => $type,
            'title' => "Documento {$type}",
            'body' => "Texto de teste do documento {$type}, usado apenas nos testes automatizados.",
            'effective_from' => now()->toDateString(),
        ])->assertCreated()->json('data.id');
        $admin->postJson("/api/v1/admin/legal-documents/{$id}/approve", ['reviewed' => true])->assertOk();
        $admin->postJson("/api/v1/admin/legal-documents/{$id}/publish")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }
}
