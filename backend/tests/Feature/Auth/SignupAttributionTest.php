<?php

namespace Tests\Feature\Auth;

use App\Domain\Admin\Queries\SalesFunnelReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Origem de campanha do cadastro gratuito: só utm_source/medium/campaign em
 * um evento agregado, sem vínculo com a conta, sem identificadores de clique e
 * sem dados pessoais. O cadastro funciona igual com ou sem UTMs.
 */
final class SignupAttributionTest extends TestCase
{
    use RefreshTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerCommercialRegistration();
    }

    public function test_signup_records_only_sanitized_campaign_without_linking_the_user(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload([
            'attribution' => [
                'utm_source' => 'Instagram',
                'utm_medium' => 'reels',
                'utm_campaign' => 'lancamento',
                'utm_content' => 'reel01',
                'gclid' => 'abc123',
                'fbclid' => 'fb456',
                'email' => 'nao-deve@guardar.com',
                'landing_path' => '/produtos/n1rota/',
            ],
        ]))->assertCreated();

        $event = DB::table('sales.funnel_events')->where('event_name', 'sign_up')->sole();
        $this->assertSame('instagram', $event->utm_source);
        $this->assertSame('reels', $event->utm_medium);
        $this->assertSame('lancamento', $event->utm_campaign);
        $this->assertSame('/cadastro', $event->path);
        $this->assertNull($event->intent_id);
        $this->assertNull($event->subscription_id);

        // Nada que identifique a pessoa ou o clique fica no evento.
        $stored = json_encode(DB::table('sales.funnel_events')->get(), JSON_THROW_ON_ERROR);
        foreach (['abc123', 'fb456', 'guardar.com', 'ana.cadastro@example.com'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stored);
        }
        // E não vai para nenhuma plataforma de anúncio.
        $this->assertSame(0, DB::table('sales.conversion_dispatches as d')->join('sales.funnel_events as e', 'e.id', '=', 'd.funnel_event_id')->where('e.event_name', 'sign_up')->count());
    }

    public function test_signup_without_campaign_still_works_and_counts_as_direct(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload())->assertCreated();

        $event = DB::table('sales.funnel_events')->where('event_name', 'sign_up')->sole();
        $this->assertNull($event->utm_source);
        $this->assertNull($event->utm_campaign);
    }

    public function test_personal_data_disguised_as_utm_is_discarded(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload([
            'attribution' => ['utm_source' => 'joao@example.com', 'utm_campaign' => '(51) 99999-1234'],
        ]))->assertCreated();

        $event = DB::table('sales.funnel_events')->where('event_name', 'sign_up')->sole();
        $this->assertNull($event->utm_source);
        $this->assertNull($event->utm_campaign);
    }

    public function test_malformed_attribution_never_blocks_signup_and_is_ignored(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload(['attribution' => 'instagram']))
            ->assertCreated();

        $event = DB::table('sales.funnel_events')->where('event_name', 'sign_up')->sole();
        $this->assertNull($event->utm_source);
    }

    public function test_unexpected_extensive_or_nested_values_do_not_cause_errors(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload([
            'attribution' => [
                'utm_source' => str_repeat('a', 500),
                'utm_medium' => ['aninhado' => 'x'],
                'utm_campaign' => 12345,
                'utm_term' => "linha\nquebrada\x00",
                'qualquer_coisa' => 'ignorado',
                'nome' => 'Ana',
            ],
        ]))->assertCreated();

        $event = DB::table('sales.funnel_events')->where('event_name', 'sign_up')->sole();
        $this->assertNull($event->utm_source);
        $this->assertNull($event->utm_medium);
        $this->assertNull($event->utm_campaign);
        $this->assertStringNotContainsString('Ana', json_encode(DB::table('sales.funnel_events')->get(), JSON_THROW_ON_ERROR));
    }

    public function test_failed_signups_are_not_counted(): void
    {
        $campaign = ['attribution' => ['utm_source' => 'instagram', 'utm_campaign' => 'lancamento']];

        // Dados inválidos: nenhuma conta, nenhuma contagem.
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload([...$campaign, 'password_confirmation' => 'outra']))
            ->assertUnprocessable();
        $this->assertSame(0, DB::table('sales.funnel_events')->where('event_name', 'sign_up')->count());

        // Cadastro válido conta uma vez; repetir o envio com o mesmo e-mail não conta de novo.
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload($campaign))->assertCreated();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload($campaign))->assertAccepted();

        $this->assertSame(1, DB::table('sales.funnel_events')->where('event_name', 'sign_up')->count());
    }

    public function test_drivers_cannot_read_the_acquisition_counters(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload())->assertCreated();

        // Sessão de motorista não é sessão de admin: o painel recusa.
        $this->fromSpa()->getJson('/api/v1/admin/funnel')->assertUnauthorized();
    }

    public function test_acquisition_report_counts_signups_by_campaign(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload([
            'attribution' => ['utm_source' => 'instagram', 'utm_medium' => 'reels', 'utm_campaign' => 'lancamento'],
        ]))->assertCreated();
        // Segundo visitante: sessão nova (o cadastro só aceita quem não está logado).
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->payload(['email' => 'outra.pessoa@example.com']))
            ->assertCreated();

        $report = app(SalesFunnelReport::class)->build(CarbonImmutable::now()->subDays(30), simulated: false);

        $this->assertSame(2, $report['events']['sign_up']['count']);
        $this->assertEqualsCanonicalizing([
            ['source' => 'instagram', 'medium' => 'reels', 'campaign' => 'lancamento', 'signups' => 1],
            ['source' => '(direto)', 'medium' => '—', 'campaign' => '—', 'signups' => 1],
        ], $report['signups_by_source']);
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ana Cadastro',
            'email' => 'ana.cadastro@example.com',
            'password' => 'senhaForte123',
            'password_confirmation' => 'senhaForte123',
            'profile_type' => 'owner',
        ], $overrides);
    }
}
