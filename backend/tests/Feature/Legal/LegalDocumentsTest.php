<?php

namespace Tests\Feature\Legal;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Gateway\SimulatedGateway;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Contratos e termos: rascunho → aprovado → publicado, texto imutável após
 * aprovação, sem retroatividade, e aceite explícito na contratação,
 * separado do consentimento de marketing.
 */
final class LegalDocumentsTest extends TestCase
{
    use RefreshTestDatabase;

    private AdminUser $owner;

    private AdminUser $manager;

    protected function setUp(): void
    {
        parent::setUp();

        config(['n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.billing.simulated_webhook_secret' => 'segredo']);
        $this->activeTestPlan('legal-mensal', '30.00');
        $this->owner = AdminUser::create(['name' => 'Olga', 'email' => 'olga@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Owner]);
        $this->manager = AdminUser::create(['name' => 'Mário', 'email' => 'mario@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Manager]);
    }

    public function test_document_lifecycle_requires_review_and_approval_before_publishing(): void
    {
        $this->asAdmin($this->manager)->postJson('/api/v1/admin/legal-documents', $this->draft())->assertForbidden();

        $id = $this->asAdmin($this->owner)->postJson('/api/v1/admin/legal-documents', $this->draft())
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.version', 1)
            ->json('data.id');

        // Rascunho não é publicado nem aparece ao público.
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$id}/publish")->assertConflict();
        $this->getJson('/api/v1/legal/documents/terms_of_use')->assertNotFound();

        $this->asAdmin($this->owner)->putJson("/api/v1/admin/legal-documents/{$id}", [...$this->draft(), 'title' => 'Termos de Uso do N1Rota'])->assertOk();
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$id}/approve", ['reviewed' => false])->assertUnprocessable();
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$id}/approve", ['reviewed' => true, 'note' => 'Revisado pela direção'])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        // Aprovado: o texto congela (API e banco).
        $this->asAdmin($this->owner)->putJson("/api/v1/admin/legal-documents/{$id}", $this->draft())->assertConflict();
        try {
            DB::transaction(fn () => DB::table('legal.documents')->where('id', $id)->update(['body' => str_repeat('alterado ', 10)]));
            $this->fail('Texto aprovado foi alterado.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('não pode ser alterado', $exception->getMessage());
        }

        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$id}/publish")->assertOk()->assertJsonPath('data.status', 'published');
        $this->getJson('/api/v1/legal/documents/terms_of_use')
            ->assertOk()
            ->assertJsonPath('data.title', 'Termos de Uso do N1Rota')
            ->assertJsonPath('data.body_hash', hash('sha256', $this->draft()['body']));

        // Nova versão publicada retira a anterior, sem apagá-la.
        $second = $this->asAdmin($this->owner)->postJson('/api/v1/admin/legal-documents', $this->draft())->assertCreated()->assertJsonPath('data.version', 2)->json('data.id');
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$second}/approve", ['reviewed' => true])->assertOk();
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$second}/publish")->assertOk();
        $this->assertSame('retired', DB::table('legal.documents')->where('id', $id)->value('status'));
        $this->getJson('/api/v1/legal/documents/terms_of_use')->assertJsonPath('data.version', 2);
    }

    public function test_checkout_requires_explicit_acceptance_and_records_the_published_versions(): void
    {
        $id = $this->publishedTerms();

        $this->fromSpa()->postJson('/api/v1/sales/intents', ['name' => 'Bruno', 'email' => 'bruno@exemplo.com', 'consent' => ['advertising' => true]])
            ->assertUnprocessable()
            ->assertJsonPath('error.fields.accept_terms.0', 'Para continuar, aceite os Termos de Uso e a Política de Privacidade.');
        $this->assertSame(0, DB::table('legal.acceptances')->count());

        $this->getJson('/api/v1/sales/offer')->assertJsonPath('data.legal_documents.0.version', 1);
        $this->fromSpa()->postJson('/api/v1/sales/intents', ['name' => 'Bruno', 'email' => 'bruno@exemplo.com', 'accept_terms' => true, 'consent' => ['advertising' => false]])
            ->assertCreated();

        $acceptance = DB::table('legal.acceptances')->sole();
        $this->assertSame($id, $acceptance->document_id);
        $this->assertSame('checkout', $acceptance->context);
        $this->assertSame(hash('sha256', $this->draft()['body']), $acceptance->body_hash);
        $this->assertNotSame('127.0.0.1', $acceptance->ip_hash, 'IP nunca é gravado em claro');
        // Marketing recusado não impede o aceite legal (são independentes).
        $this->assertFalse(json_decode((string) DB::table('sales.checkout_intents')->value('consent'), true)['advertising']);
    }

    public function test_driver_sees_own_acceptances_and_downloads_the_receipt(): void
    {
        $this->publishedTerms();
        $driver = $this->registerDriver(email: 'motorista@exemplo.com');
        $this->actingAsDriver($driver)->getJson('/api/v1/account/legal-acceptances')->assertOk()->assertJsonPath('data', []);
        $this->actingAsDriver($driver)->get('/api/v1/account/legal-acceptances/receipt.pdf')->assertNotFound();

        $this->actingAsDriver($driver)->postJson('/api/v1/sales/intents', ['accept_terms' => true])->assertCreated();

        $this->actingAsDriver($driver)->getJson('/api/v1/account/legal-acceptances')
            ->assertOk()->assertJsonPath('data.0.type', 'terms_of_use')->assertJsonPath('data.0.context', 'checkout');
        $pdf = $this->actingAsDriver($driver)->get('/api/v1/account/legal-acceptances/receipt.pdf')->assertOk();
        $this->assertStringStartsWith('%PDF-', (string) $pdf->getContent());

        $other = $this->registerDriver(email: 'outra@exemplo.com');
        $this->app['auth']->forgetGuards();
        $this->actingAsDriver($other)->getJson('/api/v1/account/legal-acceptances')->assertJsonPath('data', []);
    }

    private function publishedTerms(): string
    {
        $id = $this->asAdmin($this->owner)->postJson('/api/v1/admin/legal-documents', $this->draft())->json('data.id');
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$id}/approve", ['reviewed' => true])->assertOk();
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/legal-documents/{$id}/publish")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();

        return $id;
    }

    /** @return array<string, string> */
    private function draft(): array
    {
        return [
            'type' => 'terms_of_use',
            'title' => 'Termos de Uso',
            'body' => "Texto de teste dos termos de uso, usado apenas nos testes automatizados.\nSegunda linha.",
            'effective_from' => now()->toDateString(),
        ];
    }

    private function asAdmin(AdminUser $admin): static
    {
        return $this->fromSpa()->actingAs($admin, 'admin');
    }
}
