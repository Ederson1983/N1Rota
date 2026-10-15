<?php

namespace Tests\Feature\Admin;

use App\Domain\Billing\Gateway\SimulatedGateway;
use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** Cenários fictícios de homologação: idempotentes, removíveis e nunca em produção. */
final class LocalScenariosTest extends TestCase
{
    use RefreshTestDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['n1rota.billing.gateway' => SimulatedGateway::NAME, 'n1rota.billing.simulated_webhook_secret' => 'segredo-de-teste']);
    }

    public function test_scenarios_are_idempotent_simulated_and_never_touch_real_customers(): void
    {
        $real = $this->registerDriver(email: 'cliente.real@example.com');

        $this->artisan('n1rota:dev:scenarios')->assertSuccessful();
        $this->artisan('n1rota:dev:scenarios')->expectsOutputToContain('já existe')->assertSuccessful();

        $fictitious = User::query()->where('email', 'like', '%@cenarios.n1rota.local')->count();
        $this->assertSame(12, $fictitious);
        $this->assertSame(0, (int) DB::scalar('select count(*) from admin.billing_subscriptions() where not is_simulated'));
        $this->assertGreaterThan(0, (int) DB::scalar("select count(*) from admin.billing_transactions() where status = 'refunded'"));
        $this->assertSame(1, (int) DB::scalar("select count(*) from admin.billing_subscriptions() where status = 'past_due'"));

        $this->assertSame('active', $real->fresh()->status->value);
    }

    public function test_reset_removes_only_fictitious_customers(): void
    {
        // O reset usa a conexão de migrations: o dado precisa estar gravado nela.
        $owner = DB::connection(config('n1rota.database.migrations_connection'));
        $owner->table('core.users')->insert([
            ['id' => $fake = (string) Str::uuid7(), 'name' => 'Fictício', 'email' => 'reset@cenarios.n1rota.local', 'password' => 'x', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
            ['id' => $kept = (string) Str::uuid7(), 'name' => 'Real', 'email' => 'mantido@example.com', 'password' => 'x', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()],
        ]);

        try {
            $this->artisan('n1rota:dev:scenarios --reset')->expectsOutputToContain('removidos: 1')->assertSuccessful();
            $this->assertFalse($owner->table('core.users')->where('id', $fake)->exists());
            $this->assertTrue($owner->table('core.users')->where('id', $kept)->exists());
        } finally {
            $owner->table('core.users')->whereIn('id', [$fake, $kept])->delete();
        }
    }

    public function test_refuses_to_run_outside_local_and_testing(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('n1rota:dev:scenarios')->expectsOutputToContain('só existem em desenvolvimento')->assertFailed();
        $this->artisan('n1rota:dev:scenarios --reset')->assertFailed();
        $this->assertSame(0, User::query()->where('email', 'like', '%@cenarios.n1rota.local')->count());
    }
}
