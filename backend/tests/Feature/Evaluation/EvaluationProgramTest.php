<?php

namespace Tests\Feature\Evaluation;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Evaluation\Notifications\EvaluationGrantedNotification;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Scopes\TenantScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Programa de Avaliação: concessão (15/30 dias), vagas, revogação, expiração
 * pela data, integração com o acesso da assinatura, ausência de cobrança,
 * isolamento entre tenants e avaliações dos participantes.
 */
final class EvaluationProgramTest extends TestCase
{
    use RefreshTestDatabase;

    private AdminUser $owner;

    private AdminUser $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'n1rota.billing.enforce' => true,
            'n1rota.billing.gateway' => SimulatedGateway::NAME,
            'n1rota.billing.simulated_webhook_secret' => 'segredo-de-teste',
            'n1rota.evaluation.max_active' => 5,
        ]);
        $this->travelTo('2026-10-20 12:00:00');
        Notification::fake();
        $this->owner = AdminUser::create(['name' => 'Olga', 'email' => 'olga@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Owner]);
        $this->viewer = AdminUser::create(['name' => 'Vera', 'email' => 'vera@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Viewer]);
    }

    public function test_grant_of_fifteen_days_gives_full_access_without_charging(): void
    {
        $driver = $this->registerDriver(email: 'quinze@exemplo.com');

        $this->grant($driver, 15)->assertCreated();

        $this->billing($driver)->assertJsonPath('data.access.level', 'full')->assertJsonPath('data.access.reason', 'evaluation_active')
            ->assertJsonPath('data.subscription', null);
        $this->evaluation($driver)->assertJsonPath('data.grant.status', 'active')->assertJsonPath('data.grant.days', 15)
            ->assertJsonPath('data.access_enforced', true)
            ->assertJsonPath('data.grant.days_remaining', 15)
            ->assertJsonPath('data.grant.ends_at', '2026-11-04T12:00:00+00:00');
        $this->writeEarning($driver)->assertCreated();
        Notification::assertSentTo($driver, EvaluationGrantedNotification::class);

        // Sem cobrança: nenhuma assinatura, transação ou evento de billing foi criado.
        $this->assertSame(0, $this->asTenantOf($driver, fn () => DB::table('billing.subscriptions')->count()));
        $this->assertSame(0, $this->asTenantOf($driver, fn () => DB::table('billing.payment_transactions')->count()));
        $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.evaluation_granted', 'target_id' => $driver->id]);
    }

    public function test_with_billing_not_enforced_the_screens_are_told_access_is_unchanged(): void
    {
        config(['n1rota.billing.enforce' => false]);
        $driver = $this->registerDriver(email: 'sem-cobranca@exemplo.com');
        $this->grant($driver, 15)->assertCreated();

        $this->evaluation($driver)->assertJsonPath('data.access_enforced', false);
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/evaluation')->assertJsonPath('data.access_enforced', false);
        Notification::assertSentTo($driver, EvaluationGrantedNotification::class, function (EvaluationGrantedNotification $notification) use ($driver): bool {
            $mail = $notification->toMail($driver);
            $text = implode(' ', [...$mail->introLines, ...$mail->outroLines]);

            return ! str_contains($text, 'acesso completo') && str_contains($text, 'Programa de Avaliação do N1Rota por 15 dias');
        });
    }

    public function test_grant_of_thirty_days_and_other_durations_are_refused(): void
    {
        $driver = $this->registerDriver(email: 'trinta@exemplo.com');

        $this->grant($driver, 7)->assertUnprocessable();
        $this->grant($driver, 30)->assertCreated();

        $this->evaluation($driver)->assertJsonPath('data.grant.days', 30)->assertJsonPath('data.grant.ends_at', '2026-11-19T12:00:00+00:00');
    }

    public function test_expiration_is_applied_by_date_without_the_scheduler(): void
    {
        $driver = $this->registerDriver(email: 'expira@exemplo.com');
        $this->grant($driver, 15)->assertCreated();

        $this->travel(15)->days();

        $this->billing($driver)->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.access.reason', 'no_subscription');
        $this->evaluation($driver)->assertJsonPath('data.grant.status', 'expired')->assertJsonPath('data.grant.days_remaining', 0);
        $this->writeEarning($driver)->assertStatus(402)->assertJsonPath('error.code', 'subscription_inactive');
        // Dados preservados e leitura liberada; nada foi cobrado nem convertido em assinatura.
        $this->actingAsDriver($driver)->getJson('/api/v1/profiles/'.$this->profileOf($driver)->id.'/earnings?month=2026-10')->assertOk();
        $this->assertSame(0, $this->asTenantOf($driver, fn () => DB::table('billing.subscriptions')->count()));
    }

    public function test_revocation_ends_access_and_frees_the_slot(): void
    {
        config(['n1rota.evaluation.max_active' => 1]);
        $first = $this->registerDriver(email: 'primeiro@exemplo.com');
        $second = $this->registerDriver(email: 'segundo@exemplo.com');
        $grantId = $this->grant($first, 30)->json('data.id');

        $this->grant($second, 30)->assertStatus(409)->assertJsonPath('error.code', 'evaluation_no_slots');

        $this->asAdmin($this->owner)->postJson("/api/v1/admin/evaluation/grants/{$grantId}/revoke", ['reason' => 'Encerrado a pedido'])->assertOk();
        $this->asAdmin($this->owner)->postJson("/api/v1/admin/evaluation/grants/{$grantId}/revoke", ['reason' => 'De novo'])->assertStatus(409);

        $this->billing($first)->assertJsonPath('data.access.level', 'read_only');
        $this->evaluation($first)->assertJsonPath('data.grant.status', 'revoked');
        $this->grant($second, 30)->assertCreated();
        $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.evaluation_revoked', 'target_id' => $first->id]);
    }

    public function test_limit_of_five_simultaneous_grants(): void
    {
        $drivers = array_map(fn (int $i): User => $this->registerDriver(email: "vaga{$i}@exemplo.com"), range(1, 6));

        foreach (array_slice($drivers, 0, 5) as $driver) {
            $this->grant($driver, 15)->assertCreated();
        }
        $this->grant($drivers[5], 15)->assertStatus(409)->assertJsonPath('error.code', 'evaluation_no_slots');

        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/evaluation')
            ->assertOk()->assertJsonPath('data.slots', ['max' => 5, 'active' => 5, 'available' => 0])
            ->assertJsonCount(5, 'data.grants');

        // Expirados liberam as vagas sem apagar nada.
        $this->travel(16)->days();
        $this->grant($drivers[5], 15)->assertCreated();
        $this->asAdmin($this->viewer)->getJson('/api/v1/admin/evaluation')->assertJsonPath('data.slots.active', 1)->assertJsonCount(6, 'data.grants');
    }

    public function test_duplicate_grant_for_the_same_account_is_refused(): void
    {
        $driver = $this->registerDriver(email: 'duplo@exemplo.com');
        $this->grant($driver, 15)->assertCreated();

        $this->grant($driver, 30)->assertStatus(409)->assertJsonPath('error.code', 'evaluation_already_active');
    }

    public function test_only_authorized_admins_can_grant_and_drivers_cannot_reach_the_panel(): void
    {
        $driver = $this->registerDriver(email: 'alvo@exemplo.com');

        $this->asAdmin($this->viewer)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => 15])->assertForbidden();
        $this->freshRequestState();
        $this->actingAsDriver($driver)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => 15])->assertUnauthorized();
        $this->freshRequestState();
        $this->fromSpa()->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => 15])->assertUnauthorized();

        $this->assertSame(0, (int) DB::scalar('select admin.evaluation_active_count(now())'));
    }

    public function test_nonexistent_and_unverified_accounts_are_refused(): void
    {
        $unverified = $this->registerDriver(email: 'sem-confirmar@exemplo.com', verified: false);

        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => '01960000-0000-7000-8000-000000000000', 'days' => 15])
            ->assertNotFound()->assertJsonPath('error.code', 'evaluation_not_found');
        $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation/lookup?email=ninguem@exemplo.com')->assertNotFound();

        $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation/lookup?email=SEM-CONFIRMAR@exemplo.com')
            ->assertOk()->assertJsonPath('data.email_verified', false)->assertJsonPath('data.current_grant', null);
        $this->grant($unverified, 15)->assertUnprocessable()->assertJsonPath('error.code', 'evaluation_email_not_verified');
    }

    public function test_paid_subscription_is_not_overlapped_or_changed(): void
    {
        $this->activeTestPlan('avaliacao-mensal', '29.90');
        $driver = $this->registerDriver(email: 'pagante@exemplo.com');
        $this->actingAsDriver($driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'avaliacao-mensal', 'accept_terms' => true])->assertCreated();
        $subscription = $this->subscriptionOf($driver);
        app(SimulatedProviderEvents::class)->emit($subscription, ProviderEventType::PaymentSucceeded);
        $before = $this->subscriptionOf($driver)->only(['status', 'current_period_end', 'price_amount', 'cancel_at']);

        $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation/lookup?email=pagante@exemplo.com')->assertJsonPath('data.has_paid_access', true);
        $this->grant($driver, 30)->assertStatus(409)->assertJsonPath('error.code', 'evaluation_has_subscription');

        $this->assertEquals($before, $this->subscriptionOf($driver)->only(['status', 'current_period_end', 'price_amount', 'cancel_at']));
        $this->billing($driver)->assertJsonPath('data.access.reason', 'subscription_active');
    }

    public function test_access_and_feedback_are_isolated_between_tenants(): void
    {
        $participant = $this->registerDriver(email: 'participante@exemplo.com');
        $other = $this->registerDriver(email: 'outro@exemplo.com');
        $this->grant($participant, 15)->assertCreated();
        $this->feedback($participant, $this->validFeedback())->assertCreated();

        $this->freshRequestState();
        $this->billing($other)->assertJsonPath('data.access.level', 'read_only');
        $this->evaluation($other)->assertJsonPath('data.grant', null)->assertJsonPath('data.feedback', null);
        $this->feedback($other, $this->validFeedback())->assertForbidden();
        $this->assertSame(0, $this->asTenantOf($other, fn () => DB::table('evaluation.grants')->count() + DB::table('evaluation.feedback')->count()));
    }

    public function test_feedback_is_recorded_versioned_and_readable_only_in_the_panel(): void
    {
        $driver = $this->registerDriver(email: 'avaliador@exemplo.com');
        $this->grant($driver, 30)->assertCreated();

        $this->feedback($driver, ['overall' => 6, 'ease' => 0, 'features' => 'talvez'])->assertUnprocessable()
            ->assertJsonValidationErrorFor('overall', 'error.fields')->assertJsonValidationErrorFor('features', 'error.fields');

        $this->feedback($driver, [...$this->validFeedback(), 'difficulties' => "<script>alert(1)</script>\x07 Falta filtro"])->assertCreated();
        $this->feedback($driver, [...$this->validFeedback(), 'overall' => 5, 'comment' => 'Mudei de ideia: ótimo.'])
            ->assertCreated()->assertJsonPath('data.versions', 2)->assertJsonPath('data.feedback.overall', 5);

        $rows = $this->asAdmin($this->viewer)->getJson('/api/v1/admin/evaluation')->assertOk()->json('data.feedback');
        $this->assertCount(2, $rows);
        $this->assertSame([2, 1], array_column($rows, 'version'));
        // Texto guardado como texto puro (sem caractere de controle); a tela sempre o escapa.
        $this->assertSame('<script>alert(1)</script> Falta filtro', $rows[1]['difficulties']);

        // Somente inclusão: a role de runtime não altera nem apaga avaliações.
        foreach (['update evaluation.feedback set overall = 1', 'delete from evaluation.feedback'] as $sql) {
            $denied = false;
            try {
                $this->asTenantOf($driver, fn () => DB::transaction(fn () => DB::statement($sql)));
            } catch (QueryException $exception) {
                $denied = str_contains($exception->getMessage(), 'permission denied');
            }
            $this->assertTrue($denied, $sql);
        }
    }

    public function test_feedback_window_after_expiration_is_short_and_does_not_restore_access(): void
    {
        $driver = $this->registerDriver(email: 'final@exemplo.com');
        $this->grant($driver, 15)->assertCreated();

        $this->travel(15 + 6)->days();
        $this->feedback($driver, $this->validFeedback())->assertCreated();
        $this->writeEarning($driver)->assertStatus(402);

        $this->travel(2)->days();
        $this->feedback($driver, $this->validFeedback())->assertForbidden()->assertJsonPath('error.code', 'evaluation_closed');
    }

    public function test_feedback_submissions_are_rate_limited(): void
    {
        config(['n1rota.evaluation.feedback_per_hour' => 2]);
        $driver = $this->registerDriver(email: 'limite@exemplo.com');
        $this->grant($driver, 15)->assertCreated();

        $this->feedback($driver, $this->validFeedback())->assertCreated();
        $this->feedback($driver, $this->validFeedback())->assertCreated();
        $this->feedback($driver, $this->validFeedback())->assertTooManyRequests();
    }

    public function test_concurrent_grants_are_serialized_and_respect_the_limit(): void
    {
        // Dados gravados de verdade (fora da transação do teste) para duas conexões concorrentes.
        $owner = DB::connection(config('n1rota.database.migrations_connection'));
        $ids = ['user_a' => (string) Str::uuid7(), 'user_b' => (string) Str::uuid7(),
            'tenant_a' => (string) Str::uuid7(), 'tenant_b' => (string) Str::uuid7(),
            'admin' => (string) Str::uuid7()];

        try {
            $owner->table('core.admin_users')->insert(['id' => $ids['admin'], 'name' => 'Concorrência', 'email' => 'concorrencia@nissitech.test', 'password' => 'x', 'role' => 'owner']);
            foreach (['a', 'b'] as $k) {
                $owner->table('core.users')->insert(['id' => $ids["user_{$k}"], 'name' => "Paralelo {$k}", 'email' => "paralelo-{$k}@exemplo.com", 'password' => 'x', 'email_verified_at' => now()]);
                $owner->table('core.tenants')->insert(['id' => $ids["tenant_{$k}"], 'display_name' => "Paralelo {$k}"]);
                $owner->table('core.tenant_memberships')->insert(['id' => (string) Str::uuid7(), 'tenant_id' => $ids["tenant_{$k}"], 'user_id' => $ids["user_{$k}"], 'role' => 'owner']);
            }

            $first = $this->runtimePdo();
            $second = $this->runtimePdo();
            $first->beginTransaction();
            $first->query("select admin.grant_evaluation('{$ids['user_a']}', 15, '{$ids['admin']}', 1, now())");

            // A segunda ativação espera a primeira (trava de transação): não passa à frente.
            $second->exec("set lock_timeout = '300ms'");
            $blocked = false;
            try {
                $second->query("select admin.grant_evaluation('{$ids['user_b']}', 15, '{$ids['admin']}', 1, now())");
            } catch (\PDOException $exception) {
                $blocked = $exception->getCode() === '55P03';
            }
            $this->assertTrue($blocked, 'a segunda ativação deveria aguardar a primeira');

            $first->commit();
            // Depois da primeira, a vaga única já está ocupada.
            $refused = null;
            try {
                $second->query("select admin.grant_evaluation('{$ids['user_b']}', 15, '{$ids['admin']}', 1, now())");
            } catch (\PDOException $exception) {
                $refused = $exception->getMessage();
            }
            $this->assertStringContainsString('no_slots', (string) $refused);
            $this->assertSame(1, (int) $owner->scalar('select count(*) from evaluation.grants where tenant_id in (?, ?)', [$ids['tenant_a'], $ids['tenant_b']]));
        } finally {
            $owner->table('evaluation.grants')->whereIn('tenant_id', [$ids['tenant_a'], $ids['tenant_b']])->delete();
            $owner->table('core.tenant_memberships')->whereIn('tenant_id', [$ids['tenant_a'], $ids['tenant_b']])->delete();
            $owner->table('core.tenants')->whereIn('id', [$ids['tenant_a'], $ids['tenant_b']])->delete();
            $owner->table('core.users')->whereIn('id', [$ids['user_a'], $ids['user_b']])->delete();
            $owner->table('core.admin_users')->where('id', $ids['admin'])->delete();
        }
    }

    /** Cada chamada simula um acesso novo (o teste viaja no tempo além dos 30 min de inatividade). */
    private function freshRequestState(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }

    private function runtimePdo(): \PDO
    {
        $config = config('database.connections.'.config('n1rota.database.runtime_connection'));
        $pdo = new \PDO("pgsql:host={$config['host']};port={$config['port']};dbname={$config['database']}", $config['username'], $config['password']);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    private function grant(User $user, int $days): TestResponse
    {
        $this->freshRequestState();

        return $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $user->id, 'days' => $days]);
    }

    private function asAdmin(AdminUser $admin): static
    {
        $this->freshRequestState();

        return $this->fromSpa()->actingAs($admin, 'admin');
    }

    private function billing(User $user): TestResponse
    {
        $this->freshRequestState();

        return $this->actingAsDriver($user)->getJson('/api/v1/billing/subscription');
    }

    private function evaluation(User $user): TestResponse
    {
        $this->freshRequestState();

        return $this->actingAsDriver($user)->getJson('/api/v1/evaluation');
    }

    /** @param  array<string, mixed>  $body */
    private function feedback(User $user, array $body): TestResponse
    {
        $this->freshRequestState();

        return $this->actingAsDriver($user)->postJson('/api/v1/evaluation/feedback', $body);
    }

    private function writeEarning(User $user): TestResponse
    {
        $this->freshRequestState();

        return $this->actingAsDriver($user)->postJson('/api/v1/profiles/'.$this->profileOf($user)->id.'/earnings', [
            'work_date' => '2026-10-20', 'platform' => 'uber', 'shift' => 'morning', 'amount' => '100.00', 'amount_basis' => 'net',
        ]);
    }

    private function subscriptionOf(User $user): Subscription
    {
        return $this->asTenantOf($user, fn () => Subscription::withoutGlobalScope(TenantScope::class)->sole());
    }

    /** @return array<string, mixed> */
    private function validFeedback(): array
    {
        return ['overall' => 4, 'ease' => 5, 'features' => 'partial', 'suggestions' => 'Exportar para planilha.'];
    }
}
