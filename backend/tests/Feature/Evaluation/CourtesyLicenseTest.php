<?php

namespace Tests\Feature\Evaluation;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Billing\Actions\StartSubscription;
use App\Domain\Billing\Enums\SubscriptionStatus;
use App\Domain\Billing\Gateway\PaymentGateway;
use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Billing\Models\Plan;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Models\TenantMembership;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Mockery;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class CourtesyLicenseTest extends TestCase
{
    use RefreshTestDatabase;

    private AdminUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['n1rota.billing.enforce' => true, 'n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.evaluation.max_active' => 5]);
        $this->travelTo('2026-10-20 12:00:00');
        Notification::fake();
        Http::preventStrayRequests();
        $this->owner = $this->admin(AdminRole::Owner);
    }

    public function test_six_twelve_and_unlimited_months_give_full_access_without_billing_records(): void
    {
        foreach ([6, 12, null] as $months) {
            $driver = $this->registerDriver();
            $id = $this->grant($driver, $months)->assertCreated()->json('data.id');
            $this->billing($driver)->assertOk()
                ->assertJsonPath('data.access.level', 'full')
                ->assertJsonPath('data.access.reason', 'courtesy_active')
                ->assertJsonPath('data.subscription', null)
                ->assertJsonPath('data.license.kind', 'courtesy')
                ->assertJsonPath('data.license.status', 'active')
                ->assertJsonPath('data.license.months', $months)
                ->assertJsonPath('data.license.starts_at', '2026-10-20T12:00:00+00:00')
                ->assertJsonPath('data.license.ends_at', $months === null ? null : now()->addMonthsNoOverflow($months)->toIso8601String())
                ->assertJsonPath('data.license.ended_at', null);
            $this->assertRowsPerTenant('billing.subscriptions', [[$driver, 0]]);
            $this->assertRowsPerTenant('billing.payment_transactions', [[$driver, 0]]);
            $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.courtesy_granted', 'target_type' => 'user', 'target_id' => $driver->id]);
            $this->asTenantOf($driver, fn () => $this->assertDatabaseHas('evaluation.grants', ['id' => $id, 'kind' => 'courtesy', 'months' => $months, 'days' => null, 'grant_reason' => 'Parceria aprovada']));
        }
        Http::assertNothingSent();
    }

    public function test_courtesies_do_not_consume_the_five_evaluation_slots_and_lookup_identifies_them(): void
    {
        foreach (range(1, 5) as $unused) {
            $driver = $this->registerDriver();
            $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => 15])->assertCreated();
        }
        $courtesy = $this->registerDriver(email: 'licenca@example.test');
        $id = $this->grant($courtesy, null)->assertCreated()->json('data.id');
        $index = $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation')->assertOk()
            ->assertJsonPath('data.slots', ['max' => 5, 'active' => 5, 'available' => 0])->assertJsonCount(6, 'data.grants');
        $row = collect($index->json('data.grants'))->firstWhere('id', $id);
        $this->assertSame('courtesy', $row['kind']);
        $this->assertNull($row['days']);
        $this->assertNull($row['months']);
        $this->assertNull($row['ends_at']);
        $this->assertSame('Parceria aprovada', $row['grant_reason']);
        $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation/lookup?email=LICENCA@example.test')->assertOk()
            ->assertJsonPath('data.current_grant.kind', 'courtesy')->assertJsonPath('data.current_grant.id', $id)
            ->assertJsonPath('data.has_open_subscription', false);
    }

    public function test_invalid_terms_and_missing_or_invalid_reasons_are_refused_without_creating_a_grant(): void
    {
        $driver = $this->registerDriver();
        foreach ([[], ['reason' => ''], ['reason' => 'ab'], ['reason' => str_repeat('x', 301)], ['reason' => '   ']] as $body) {
            $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'kind' => 'courtesy', 'months' => 6, ...$body])->assertUnprocessable();
        }
        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'kind' => 'courtesy', 'months' => 3, 'reason' => 'Parceria'])->assertUnprocessable();
        $this->assertRowsPerTenant('evaluation.grants', [[$driver, 0]]);
    }

    public function test_only_owner_and_manager_can_grant_change_and_revoke(): void
    {
        $viewer = $this->admin(AdminRole::Viewer);
        $manager = $this->admin(AdminRole::Manager);
        $driver = $this->registerDriver();
        $body = ['user_id' => $driver->id, 'kind' => 'courtesy', 'months' => 6, 'reason' => 'Parceria aprovada'];
        $this->asAdmin($viewer)->postJson('/api/v1/admin/evaluation/grants', $body)->assertForbidden();
        $id = $this->asAdmin($manager)->postJson('/api/v1/admin/evaluation/grants', $body)->assertCreated()->json('data.id');
        $this->asAdmin($viewer)->putJson('/api/v1/admin/evaluation/grants/'.$id, ['mode' => 'change', 'months' => 12, 'reason' => 'Prazo aprovado'])->assertForbidden();
        $this->asAdmin($viewer)->postJson('/api/v1/admin/evaluation/grants/'.$id.'/revoke', ['reason' => 'Fim da parceria'])->assertForbidden();
        $this->freshSession();
        $this->actingAsDriver($driver)->putJson('/api/v1/admin/evaluation/grants/'.$id, ['mode' => 'change', 'months' => 12, 'reason' => 'Prazo aprovado'])->assertUnauthorized();
        $this->asAdmin($manager)->putJson('/api/v1/admin/evaluation/grants/'.$id, ['mode' => 'change', 'months' => 12, 'reason' => 'Prazo aprovado'])->assertOk();
        $this->asAdmin($manager)->postJson('/api/v1/admin/evaluation/grants/'.$id.'/revoke', ['reason' => 'Fim da parceria'])->assertOk();
    }

    public function test_renew_change_and_revoke_keep_history_and_are_audited(): void
    {
        $this->activeTestPlan('courtesy-revoked', '29.90');
        $driver = $this->registerDriver();
        $id = $this->grant($driver, 6)->assertCreated()->json('data.id');
        $this->travel(1)->months();
        $this->change($id, 'renew', 6)->assertOk();
        $this->billing($driver)->assertJsonPath('data.license.ends_at', '2027-10-20T12:00:00+00:00');
        $this->change($id, 'change', null)->assertOk();
        $this->billing($driver)->assertJsonPath('data.license.ends_at', null);
        $this->travel(20)->years();
        $this->billing($driver)->assertJsonPath('data.license.status', 'active');
        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants/'.$id.'/revoke', ['reason' => 'Fraude confirmada', 'mode' => 'immediate', 'exception' => 'fraud'])->assertOk();
        $this->billing($driver)->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.license.status', 'revoked')
            ->assertJsonPath('data.license.ended_at', now()->toIso8601String());
        $this->change($id, 'renew', 6)->assertStatus(409);
        foreach (['granted', 'renewed', 'changed', 'revoked'] as $action) {
            $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.courtesy_'.$action, 'target_type' => 'user', 'target_id' => $driver->id]);
        }
        $this->assertRowsPerTenant('evaluation.grants', [[$driver, 1]]);
        $this->freshSession();
        $this->actingAsDriver($driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'courtesy-revoked', 'accept_terms' => true])->assertCreated();
    }

    public function test_only_registered_verified_accounts_can_receive_courtesy_and_active_grants_cannot_overlap(): void
    {
        $unverified = $this->registerDriver(verified: false);
        $this->grant($unverified, 6)->assertUnprocessable()->assertJsonPath('error.code', 'evaluation_email_not_verified');
        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => '01960000-0000-7000-8000-000000000000', 'kind' => 'courtesy', 'months' => null, 'reason' => 'Parceria aprovada'])->assertNotFound();
        $driver = $this->registerDriver();
        $this->grant($driver, 6)->assertCreated();
        $this->grant($driver, 12)->assertStatus(409)->assertJsonPath('error.code', 'evaluation_already_active');
        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => 15])->assertStatus(409);
        $this->assertRowsPerTenant('evaluation.grants', [[$driver, 1], [$unverified, 0]]);
    }

    public function test_change_validates_reason_mode_term_and_refuses_evaluation_grants(): void
    {
        $driver = $this->registerDriver();
        $id = $this->grant($driver, 6)->assertCreated()->json('data.id');
        foreach ([['mode' => 'change', 'months' => 12], ['mode' => 'invalid', 'months' => 6, 'reason' => 'Motivo'], ['mode' => 'change', 'months' => 2, 'reason' => 'Motivo']] as $body) {
            $this->asAdmin($this->owner)->putJson('/api/v1/admin/evaluation/grants/'.$id, $body)->assertUnprocessable();
        }
        $other = $this->registerDriver();
        $evaluation = $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $other->id, 'days' => 30])->assertCreated()->json('data.id');
        $this->change($evaluation, 'change', 6)->assertStatus(409);
        $this->billing($driver)->assertJsonPath('data.license.ends_at', '2027-04-20T12:00:00+00:00');
    }

    public function test_both_profiles_keep_data_and_exports_after_expiration_and_can_subscribe_explicitly(): void
    {
        $this->activeTestPlan('courtesy-followup', '29.90');
        foreach (ProfileType::cases() as $type) {
            $driver = $this->registerDriver(profileType: $type);
            $this->grant($driver, 6)->assertCreated();
            $profile = $this->profileOf($driver, $type);
            $path = '/api/v1/profiles/'.$profile->id.'/earnings';
            $this->freshSession();
            $this->actingAsDriver($driver)->postJson($path, ['work_date' => now()->toDateString(), 'platform' => 'uber', 'shift' => 'morning', 'amount' => '100.00', 'amount_basis' => 'net'])->assertCreated();
            $month = now()->format('Y-m');
            $this->travel(6)->months();
            $this->billing($driver)->assertJsonPath('data.access.level', 'read_only')->assertJsonPath('data.license.status', 'expired')
                ->assertJsonPath('data.license.ended_at', now()->toIso8601String())->assertJsonPath('data.subscription', null);
            $this->actingAsDriver($driver)->postJson($path, ['work_date' => now()->toDateString(), 'platform' => 'uber', 'shift' => 'morning', 'amount' => '100.00', 'amount_basis' => 'net'])->assertStatus(402);
            $this->actingAsDriver($driver)->getJson($path.'?month='.$month)->assertOk()->assertJsonCount(1, 'data');
            $this->actingAsDriver($driver)->get('/api/v1/profiles/'.$profile->id.'/reports/monthly.csv?month='.$month)->assertOk();
            $this->assertRowsPerTenant('billing.subscriptions', [[$driver, 0]]);
            $this->actingAsDriver($driver)->postJson('/api/v1/billing/subscription', ['plan_code' => 'courtesy-followup', 'accept_terms' => true])->assertCreated();
        }
        Http::assertNothingSent();
    }

    public function test_active_courtesy_blocks_gateway_mutations_and_is_isolated_by_rls(): void
    {
        $this->activeTestPlan('courtesy-blocked', '29.90');
        $driver = $this->registerDriver();
        $other = $this->registerDriver();
        $id = $this->grant($driver, null)->assertCreated()->json('data.id');
        $gateway = Mockery::mock(PaymentGateway::class);
        $gateway->shouldNotReceive('openSubscription');
        $gateway->shouldNotReceive('changePaymentMethod');
        $gateway->shouldNotReceive('pendingCheckoutUrl');
        try {
            $tenant = $this->tenantOf($driver);
            $membership = TenantMembership::where('user_id', $driver->id)->sole();
            app(TenantTransaction::class)->runAs($tenant, $membership, fn () => app(StartSubscription::class)->handle(Plan::where('code', 'courtesy-blocked')->sole(), $gateway));
            $this->fail('Licenca ativa permitiu contratacao.');
        } catch (ConflictHttpException $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
        $this->billing($other)->assertJsonPath('data.license', null)->assertJsonPath('data.access.level', 'read_only');
        $this->assertRowsPerTenant('evaluation.grants', [[$other, 0], [$driver, 1]]);
        $this->asTenantOf($other, fn () => $this->assertNull(DB::table('evaluation.grants')->where('id', $id)->first()));
        foreach (['update evaluation.grants set ends_at = now()', 'delete from evaluation.grants'] as $sql) {
            try {
                $this->asTenantOf($driver, fn () => DB::transaction(fn () => DB::statement($sql)));
                $this->fail('Runtime alterou licenca diretamente.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('permission denied', $exception->getMessage());
            }
        }
        $this->billing($driver)->assertJsonPath('data.license.status', 'active');
        Http::assertNothingSent();
    }

    public function test_open_paid_subscriptions_prevent_courtesy_without_mutating_them(): void
    {
        $planId = $this->activeTestPlan('courtesy-conflict', '29.90');
        foreach ([SubscriptionStatus::Pending, SubscriptionStatus::Active, SubscriptionStatus::PastDue, SubscriptionStatus::Suspended] as $status) {
            $driver = $this->registerDriver();
            $tenant = $this->tenantOf($driver);
            $membership = TenantMembership::where('user_id', $driver->id)->sole();
            app(TenantTransaction::class)->runAs($tenant, $membership, function () use ($planId, $status): void {
                $subscription = new Subscription(['plan_id' => $planId, 'provider' => 'simulated', 'is_simulated' => true]);
                $subscription->applyContract(Plan::findOrFail($planId));
                $subscription->status = $status;
                $subscription->save();
            });
            $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation/lookup?email='.urlencode($driver->email))->assertOk()->assertJsonPath('data.has_open_subscription', true);
            $this->grant($driver, 6)->assertStatus(409)->assertJsonPath('error.code', 'evaluation_has_subscription');
            $this->assertRowsPerTenant('evaluation.grants', [[$driver, 0]]);
            $this->asTenantOf($driver, fn () => $this->assertSame($status->value, DB::table('billing.subscriptions')->sole()->status));
        }
        Http::assertNothingSent();
    }

    public function test_successive_grants_with_equal_creation_times_select_the_current_license_and_preserve_feedback(): void
    {
        $driver = $this->registerDriver();
        $evaluationId = $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => 15])
            ->assertCreated()->json('data.id');
        $this->freshSession();
        $this->actingAsDriver($driver)->postJson('/api/v1/evaluation/feedback', [
            'overall' => 4, 'ease' => 5, 'features' => 'partial', 'comment' => 'Historico da avaliacao preservado',
        ])->assertCreated();
        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants/'.$evaluationId.'/revoke', ['reason' => 'Substituida por cortesia'])->assertOk();

        // PostgreSQL now() permanece fixo na transacao: as tres concessoes empatam em created_at.
        $unlimitedId = $this->grant($driver, null)->assertCreated()->json('data.id');
        $this->billing($driver)->assertJsonPath('data.access.reason', 'courtesy_active')
            ->assertJsonPath('data.license.status', 'active')->assertJsonPath('data.license.months', null);
        $this->freshSession();
        $this->actingAsDriver($driver)->getJson('/api/v1/evaluation')->assertOk()
            ->assertJsonPath('data.grant.status', 'revoked')->assertJsonPath('data.grant.days', 15)
            ->assertJsonPath('data.feedback.comment', 'Historico da avaliacao preservado')->assertJsonPath('data.versions', 1);

        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants/'.$unlimitedId.'/revoke', ['reason' => 'Medida de segurança confirmada', 'mode' => 'immediate', 'exception' => 'security'])->assertOk();
        $newId = $this->grant($driver, 6)->assertCreated()->json('data.id');
        $this->billing($driver)->assertJsonPath('data.access.reason', 'courtesy_active')
            ->assertJsonPath('data.license.status', 'active')->assertJsonPath('data.license.months', 6)
            ->assertJsonPath('data.license.ends_at', '2027-04-20T12:00:00+00:00');
        $this->asAdmin($this->owner)->getJson('/api/v1/admin/evaluation/lookup?email='.urlencode($driver->email))->assertOk()
            ->assertJsonPath('data.current_grant.id', $newId)->assertJsonPath('data.current_grant.kind', 'courtesy')
            ->assertJsonPath('data.current_grant.status', 'active');
        $this->asTenantOf($driver, function () use ($evaluationId): void {
            $this->assertSame(1, DB::table('evaluation.grants')->distinct()->count('created_at'));
            $this->assertSame(3, DB::table('evaluation.grants')->count());
            $this->assertSame(1, DB::table('evaluation.feedback')->where('grant_id', $evaluationId)->count());
        });
    }

    private function admin(AdminRole $role): AdminUser
    {
        return AdminUser::create(['name' => $role->value, 'email' => $role->value.'@courtesy.test', 'password' => 'SenhaPainel2026!', 'role' => $role]);
    }

    private function freshSession(): void
    {
        $this->app['auth']->forgetGuards();
        $this->app['session']->driver()->flush();
    }

    private function asAdmin(AdminUser $admin): static
    {
        $this->freshSession();

        return $this->fromSpa()->actingAs($admin, 'admin');
    }

    private function grant(User $driver, ?int $months): TestResponse
    {
        return $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'kind' => 'courtesy', 'months' => $months, 'reason' => 'Parceria aprovada']);
    }

    private function change(string $id, string $mode, ?int $months): TestResponse
    {
        return $this->asAdmin($this->owner)->putJson('/api/v1/admin/evaluation/grants/'.$id, ['mode' => $mode, 'months' => $months, 'reason' => 'Novo prazo aprovado']);
    }

    private function billing(User $driver): TestResponse
    {
        $this->freshSession();

        return $this->actingAsDriver($driver)->getJson('/api/v1/billing/subscription');
    }
}
