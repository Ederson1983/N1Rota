<?php

namespace Tests\Feature\Evaluation;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Evaluation\Jobs\SendCourtesyRevocationNotice;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use RuntimeException;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

final class CourtesyRevocationTest extends TestCase
{
    use RefreshTestDatabase;

    private AdminUser $owner;

    protected function setUp(): void
    {
        parent::setUp();
        config(['n1rota.billing.enforce' => true, 'n1rota.billing.gateway' => '', 'n1rota.billing.charges_enabled' => false]);
        $this->travelTo('2026-10-20 12:00:00');
        Bus::fake([SendCourtesyRevocationNotice::class]);
        Http::preventStrayRequests();
        $this->owner = $this->admin(AdminRole::Owner);
    }

    public function test_notice_starts_only_after_successful_mail_and_preserves_access_for_168_hours(): void
    {
        [$driver, $grant] = $this->courtesy();
        $id = $this->request($grant);
        $this->assertSame('pending', $this->row($id)->state);
        $this->assertNull($this->row($id)->notice_at);
        $this->travel(2)->days();
        $this->deliver($id);
        $row = $this->row($id);
        $this->assertSame('scheduled', $row->state);
        $this->assertSame('sent', $row->notification_status);
        $this->assertSame(now()->toIso8601String(), CarbonImmutable::parse($row->notice_at)->toIso8601String());
        $this->assertSame(now()->addHours(168)->toIso8601String(), CarbonImmutable::parse($row->effective_at)->toIso8601String());
        $this->assertCount(1, Mail::getSymfonyTransport()->messages());
        $this->deliver($id);
        $this->assertCount(1, Mail::getSymfonyTransport()->messages());
        $this->billing($driver)->assertJsonPath('data.access.level', 'full')
            ->assertJsonPath('data.license.revocation.effective_at', CarbonImmutable::parse($row->effective_at)->toJSON());
        $this->travelTo(CarbonImmutable::parse($row->effective_at)->subSecond());
        $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
        $this->billing($driver)->assertJsonPath('data.access.level', 'full');
        $this->travel(1)->seconds();
        $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
        $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
        $this->assertSame('executed', $this->row($id)->state);
        $this->billing($driver)->assertJsonPath('data.license.status', 'revoked')->assertJsonPath('data.access.level', 'read_only');
        foreach (['admin.courtesy_revocation_requested', 'system.courtesy_notice_sent', 'system.courtesy_revoked'] as $action) {
            $this->assertSame(1, DB::table('core.admin_audit_log')->where('action', $action)->where('target_id', $driver->id)->count());
        }
        $this->assertRowsPerTenant('billing.subscriptions', [[$driver, 0]]);
        $this->assertRowsPerTenant('billing.payment_transactions', [[$driver, 0]]);
        Http::assertNothingSent();
    }

    public function test_failed_or_suppressed_mail_never_starts_notice_and_retry_counts_from_success(): void
    {
        [$driver, $grant] = $this->courtesy();
        $id = $this->request($grant);
        $mail = Mockery::mock(MailChannel::class);
        $mail->shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP unavailable'));
        $this->instance(MailChannel::class, $mail);
        $this->deliver($id);
        $this->assertSame('failed', $this->row($id)->state);
        $this->assertNull($this->row($id)->notice_at);
        $this->assertNull($this->row($id)->effective_at);
        $this->travel(10)->days();
        $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
        $this->billing($driver)->assertJsonPath('data.access.level', 'full');
        $suppressed = Mockery::mock(MailChannel::class);
        $suppressed->shouldReceive('send')->once()->andReturnNull();
        $this->instance(MailChannel::class, $suppressed);
        $this->deliver($id);
        $this->assertNull($this->row($id)->notice_at);
        $this->travel(5)->minutes();
        $this->app->forgetInstance(MailChannel::class);
        $this->deliver($id);
        $this->assertSame('scheduled', $this->row($id)->state);
        $this->assertSame(3, $this->row($id)->notification_attempts);
        $this->assertSame(now()->addHours(168)->toIso8601String(), CarbonImmutable::parse($this->row($id)->effective_at)->toIso8601String());
        $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'system.courtesy_notice_failed', 'target_id' => $driver->id]);
    }

    public function test_each_immediate_exception_requires_selection_and_audit_and_does_not_wait_for_mail(): void
    {
        foreach (['fraud', 'abuse', 'security'] as $exception) {
            [$driver, $grant] = $this->courtesy();
            foreach ([['mode' => 'immediate'], ['mode' => 'immediate', 'exception' => 'commercial'], ['mode' => 'immediate', 'exception' => $exception, 'reason' => '']] as $invalid) {
                $this->asAdmin($this->owner)->postJson($this->path($grant), ['reason' => 'Justificativa detalhada', ...$invalid])->assertUnprocessable();
            }
            $id = $this->request($grant, ['mode' => 'immediate', 'exception' => $exception]);
            $this->assertSame('executed', $this->row($id)->state);
            $this->assertSame($exception, $this->row($id)->exception);
            $this->billing($driver)->assertJsonPath('data.license.status', 'revoked');
            $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.courtesy_revoked', 'admin_user_id' => $this->owner->id, 'target_id' => $driver->id]);
            $this->deliver($id);
            $this->assertSame('sent', $this->row($id)->notification_status);
        }
    }

    public function test_cancel_before_or_after_notice_prevents_delivery_and_execution_and_is_audited(): void
    {
        foreach ([false, true] as $sent) {
            [$driver, $grant] = $this->courtesy();
            $id = $this->request($grant);
            if ($sent) {
                $this->deliver($id);
            }
            $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/revocations/'.$id.'/cancel', ['reason' => 'Parceria mantida'])->assertOk();
            $this->deliver($id);
            $this->travel(8)->days();
            $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
            $this->assertSame('canceled', $this->row($id)->state);
            $this->billing($driver)->assertJsonPath('data.access.level', 'full')->assertJsonPath('data.license.revocation', null);
            $this->assertDatabaseHas('core.admin_audit_log', ['action' => 'admin.courtesy_revocation_canceled', 'target_id' => $driver->id]);
        }
    }

    public function test_natural_expiration_is_not_revocation_and_notification_does_not_extend_it(): void
    {
        [$driver, $grant] = $this->courtesy(6);
        $this->travelTo('2027-04-18 12:00:00');
        $id = $this->request($grant);
        $this->deliver($id);
        $this->travelTo('2027-04-20 12:00:00');
        $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
        $this->assertSame('expired', $this->row($id)->state);
        $this->billing($driver)->assertJsonPath('data.license.status', 'expired');
        $this->asTenantOf($driver, fn () => $this->assertNull(DB::table('evaluation.grants')->where('id', $grant)->value('revoked_at')));
    }

    public function test_database_blocks_legacy_immediate_revocation_and_shortening_and_duplicate_requests(): void
    {
        [$driver, $grant] = $this->courtesy(12);
        $this->assertDatabaseRefuses(fn () => DB::transaction(fn () => DB::scalar('select admin.revoke_evaluation(?, ?, ?, ?)', [$grant, $this->owner->id, 'Encerrar agora', now()])), 'notice_required');
        $this->asAdmin($this->owner)->putJson('/api/v1/admin/evaluation/grants/'.$grant, ['mode' => 'change', 'months' => 6, 'reason' => 'Reduzir prazo'])->assertUnprocessable();
        $this->request($grant);
        $this->asAdmin($this->owner)->postJson($this->path($grant), ['reason' => 'Solicitação duplicada'])->assertConflict();
        $this->asAdmin($this->owner)->putJson('/api/v1/admin/evaluation/grants/'.$grant, ['mode' => 'renew', 'months' => 6, 'reason' => 'Renovar parceria'])->assertConflict();
        $this->billing($driver)->assertJsonPath('data.license.ends_at', '2027-10-20T12:00:00+00:00');
    }

    public function test_permissions_and_rls_protect_requests_and_runtime_has_no_direct_write(): void
    {
        [$driver, $grant] = $this->courtesy();
        $other = $this->registerDriver();
        $viewer = $this->admin(AdminRole::Viewer);
        $manager = $this->admin(AdminRole::Manager);
        $this->asAdmin($viewer)->postJson($this->path($grant), ['reason' => 'Sem permissão'])->assertForbidden();
        $this->freshSession();
        $this->actingAsDriver($driver)->postJson($this->path($grant), ['reason' => 'Sem permissão'])->assertUnauthorized();
        $id = $this->asAdmin($manager)->postJson($this->path($grant), ['reason' => 'Encerramento solicitado'])->assertOk()->json('data.revocation_id');
        $this->asAdmin($viewer)->postJson('/api/v1/admin/evaluation/revocations/'.$id.'/cancel', ['reason' => 'Sem permissão'])->assertForbidden();
        $this->assertSame(0, DB::table('evaluation.courtesy_revocations')->count());
        $this->assertRowsPerTenant('evaluation.courtesy_revocations', [[$driver, 1], [$other, 0]]);
        $this->assertDatabaseRefuses(fn () => $this->asTenantOf($driver, fn () => DB::table('evaluation.courtesy_revocations')->where('id', $id)->update(['state' => 'executed'])), 'permission denied');
        $this->asAdmin($manager)->getJson('/api/v1/admin/evaluation')->assertOk()->assertJsonPath('data.revocations.0.requested_by_name', 'manager');
    }

    public function test_scheduler_dispatches_durable_pending_notice_and_existing_terms_are_unchanged(): void
    {
        foreach ([6, 12, null] as $months) {
            [$driver, $grant] = $this->courtesy($months);
            $before = $this->asTenantOf($driver, fn () => DB::table('evaluation.grants')->where('id', $grant)->first());
            $id = $this->request($grant);
            $this->artisan('n1rota:evaluation:maintain')->assertSuccessful();
            Bus::assertDispatched(SendCourtesyRevocationNotice::class, fn ($job) => $job->revocationId === $id);
            $after = $this->asTenantOf($driver, fn () => DB::table('evaluation.grants')->where('id', $grant)->first());
            $this->assertEquals($before, $after);
        }
        foreach ([15, 30] as $days) {
            $driver = $this->registerDriver();
            $grant = $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'days' => $days])->assertCreated()->json('data.id');
            $this->asAdmin($this->owner)->postJson($this->path($grant), ['reason' => 'Fim da avaliação'])->assertOk()->assertJsonPath('data.status', 'revoked');
        }
    }

    public function test_notice_interval_is_counted_after_transport_finishes_and_cancel_after_deadline_is_refused(): void
    {
        [, $grant] = $this->courtesy();
        $id = $this->request($grant);
        $real = app(MailChannel::class);
        $slow = Mockery::mock(MailChannel::class);
        $slow->shouldReceive('send')->once()->andReturnUsing(function ($user, $notification) use ($real) {
            $this->travel(90)->seconds();

            return $real->send($user, $notification);
        });
        $this->instance(MailChannel::class, $slow);
        $this->deliver($id);
        $this->assertSame(now()->addHours(168)->toIso8601String(), CarbonImmutable::parse($this->row($id)->effective_at)->toIso8601String());
        $this->travel(168)->hours();
        $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/revocations/'.$id.'/cancel', ['reason' => 'Pedido fora do prazo'])->assertConflict();
    }

    public function test_notification_retries_stop_after_five_failures_without_removing_access(): void
    {
        [$driver, $grant] = $this->courtesy();
        $id = $this->request($grant);
        $mail = Mockery::mock(MailChannel::class);
        $mail->shouldReceive('send')->times(5)->andReturnNull();
        $this->instance(MailChannel::class, $mail);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->deliver($id);
            $this->travel(5)->minutes();
        }
        $this->assertSame(5, $this->row($id)->notification_attempts);
        $this->assertSame('failed', $this->row($id)->state);
        $this->assertNull($this->row($id)->effective_at);
        $this->billing($driver)->assertJsonPath('data.access.level', 'full');
    }

    private function assertDatabaseRefuses(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail('A operação deveria ter sido recusada.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function row(string $id): object
    {
        return DB::selectOne('select * from admin.courtesy_revocations() where id = ?', [$id]);
    }

    private function deliver(string $id): void
    {
        $this->app->call([new SendCourtesyRevocationNotice($id), 'handle']);
    }

    private function path(string $grant): string
    {
        return '/api/v1/admin/evaluation/grants/'.$grant.'/revoke';
    }

    private function request(string $grant, array $body = []): string
    {
        return $this->asAdmin($this->owner)->postJson($this->path($grant), ['reason' => 'Encerramento justificado da parceria', ...$body])->assertOk()->json('data.revocation_id');
    }

    private function courtesy(?int $months = null): array
    {
        $driver = $this->registerDriver();
        $id = $this->asAdmin($this->owner)->postJson('/api/v1/admin/evaluation/grants', ['user_id' => $driver->id, 'kind' => 'courtesy', 'months' => $months, 'reason' => 'Parceria aprovada'])->assertCreated()->json('data.id');

        return [$driver, $id];
    }

    private function admin(AdminRole $role): AdminUser
    {
        return AdminUser::create(['name' => $role->value, 'email' => $role->value.'@notice.test', 'password' => 'SenhaPainel2026!', 'role' => $role]);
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

    private function billing(User $driver): TestResponse
    {
        $this->freshSession();

        return $this->actingAsDriver($driver)->getJson('/api/v1/billing/subscription');
    }
}
