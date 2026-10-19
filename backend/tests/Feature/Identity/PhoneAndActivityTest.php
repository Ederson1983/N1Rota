<?php

namespace Tests\Feature\Identity;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Actions\RecordUserActivity;
use App\Domain\Identity\BrazilianPhone;
use App\Domain\Identity\Models\User;
use App\Domain\Privacy\Notifications\ConfirmAccountDeletionNotification;
use App\Domain\Privacy\PersonalDataDocument;
use App\Http\Middleware\EnforceIdleTimeout;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Telefone/WhatsApp opcional, última atividade (no máximo 1 gravação por
 * minuto) e indicadores "Ativos agora" (5 min) e "Ativos hoje" (00h Brasília).
 */
final class PhoneAndActivityTest extends TestCase
{
    use RefreshTestDatabase;

    private AdminUser $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->offerCommercialRegistration();

        Notification::fake();
        $this->admin = AdminUser::create(['name' => 'Vera', 'email' => 'vera@nissitech.test', 'password' => 'senhaDoPainel2026!', 'role' => AdminRole::Viewer]);
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function phones(): iterable
    {
        yield 'celular formatado' => ['(11) 91234-5678', '+5511912345678'];
        yield 'celular só dígitos' => ['11912345678', '+5511912345678'];
        yield 'celular com +55' => ['+55 21 99876-5432', '+5521998765432'];
        yield 'celular com 0 antes do DDD' => ['0 11 91234-5678', '+5511912345678'];
        yield 'fixo' => ['(11) 3234-5678', '+551132345678'];
        yield 'fixo com 55 sem +' => ['55 31 2345-6789', '+553123456789'];
        yield 'DDD inexistente' => ['(20) 91234-5678', null];
        yield 'DDD com zero' => ['(01) 91234-5678', null];
        yield 'celular sem o 9' => ['(11) 8123-4567', null];
        yield 'fixo começando por 9 com 10 dígitos' => ['(11) 9123-4567', null];
        yield 'curto demais' => ['1234-5678', null];
        yield 'longo demais' => ['(11) 91234-56789', null];
        yield 'outro país' => ['+1 415 555 2671', null];
        yield 'letras' => ['(11) 9123A-5678', null];
    }

    #[DataProvider('phones')]
    public function test_brazilian_phone_normalization(string $input, ?string $expected): void
    {
        $this->assertSame($expected, BrazilianPhone::normalize($input));
    }

    public function test_whatsapp_link_only_for_mobile_numbers(): void
    {
        $this->assertSame('https://wa.me/5511912345678', BrazilianPhone::whatsappUrl('+5511912345678'));
        $this->assertNull(BrazilianPhone::whatsappUrl('+551132345678'));
        $this->assertNull(BrazilianPhone::whatsappUrl(null));
    }

    public function test_signup_stores_optional_phone_in_e164(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->signup('com.telefone@example.com', '(11) 91234-5678'))
            ->assertCreated()
            ->assertJsonMissingPath('data.phone');

        $this->assertDatabaseHas('core.users', ['email' => 'com.telefone@example.com', 'phone' => '+5511912345678']);
    }

    public function test_signup_without_phone_still_works(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->signup('sem.telefone@example.com'))
            ->assertCreated()
            ->assertJsonMissingPath('data.phone');

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->fromSpa()->postJson('/api/v1/auth/register', [...$this->signup('vazio@example.com'), 'phone' => '   '])->assertCreated();

        $this->assertDatabaseHas('core.users', ['email' => 'sem.telefone@example.com', 'phone' => null]);
        $this->assertDatabaseHas('core.users', ['email' => 'vazio@example.com', 'phone' => null]);
    }

    public function test_signup_rejects_invalid_phone_without_creating_the_account(): void
    {
        $this->fromSpa()->postJson('/api/v1/auth/register', $this->signup('invalido@example.com', '(20) 1234'))
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('phone', 'error.fields');

        $this->assertDatabaseMissing('core.users', ['email' => 'invalido@example.com']);
    }

    public function test_existing_users_have_no_phone_and_no_activity(): void
    {
        $driver = $this->registerDriver();

        $this->assertNull($driver->fresh()->phone);
        $this->assertNull($driver->fresh()->last_seen_at);
    }

    public function test_profile_sets_keeps_and_clears_the_phone(): void
    {
        $driver = $this->registerDriver();
        $payload = ['name' => 'Ana Lima', 'city' => null, 'platforms' => [], 'timezone' => 'America/Sao_Paulo'];

        $this->actingAsDriver($driver)->putJson('/api/v1/account', [...$payload, 'phone' => '(21) 3234-5678'])->assertOk();
        $this->assertSame('+552132345678', $driver->fresh()->phone);
        $this->getJson('/api/v1/me')->assertJsonPath('data.phone', '+552132345678');

        // Cliente antigo (sem o campo): mantém o telefone.
        $this->putJson('/api/v1/account', $payload)->assertOk();
        $this->assertSame('+552132345678', $driver->fresh()->phone);

        $this->putJson('/api/v1/account', [...$payload, 'phone' => '9999'])
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('phone', 'error.fields');
        $this->assertSame('+552132345678', $driver->fresh()->phone);

        $this->putJson('/api/v1/account', [...$payload, 'phone' => ''])->assertOk();
        $this->assertNull($driver->fresh()->phone);
    }

    public function test_database_rejects_phone_outside_e164(): void
    {
        $driver = $this->registerDriver();

        $this->expectException(QueryException::class);
        DB::table('core.users')->where('id', $driver->id)->update(['phone' => '11912345678']);
    }

    public function test_authenticated_activity_is_recorded_at_most_once_per_minute(): void
    {
        $driver = $this->registerDriver();
        $start = CarbonImmutable::parse('2026-10-18 15:00:00', 'UTC');
        $this->travelTo($start);

        $this->actingAsDriver($driver)->getJson('/api/v1/me')->assertOk();
        $this->assertEquals($start, $this->lastSeen($driver));

        $this->travelTo($start->addSeconds(40));
        $this->getJson('/api/v1/me')->assertOk();
        $this->assertEquals($start, $this->lastSeen($driver), 'dentro do mesmo minuto não regrava');

        $this->travelTo($start->addSeconds(61));
        $this->getJson('/api/v1/me')->assertOk();
        $this->assertEquals($start->addSeconds(61), $this->lastSeen($driver));
    }

    public function test_concurrent_sessions_write_only_once_per_minute(): void
    {
        $driver = $this->registerDriver();
        $start = CarbonImmutable::parse('2026-10-18 15:00:00', 'UTC');
        $this->travelTo($start);
        DB::table('core.users')->where('id', $driver->id)->update(['last_seen_at' => $start->subSeconds(30)]);

        // Outra aba/dispositivo: sessão nova, sem a marca da última gravação.
        $request = Request::create('/api/v1/me');
        $request->setLaravelSession($this->app['session']->driver());
        $request->session()->flush();

        app(RecordUserActivity::class)->handle($request, $driver->id);
        $this->app->terminate();
        $this->assertEquals($start->subSeconds(30), $this->lastSeen($driver), 'o UPDATE condicional barra a 2ª gravação no minuto');

        // Duas gravações disputando o mesmo minuto: só a primeira altera a linha.
        $this->travelTo($start->addSeconds(45));
        $at = now()->format('Y-m-d H:i:s.uP');
        app(RecordUserActivity::class)->write($driver->id, $at);
        app(RecordUserActivity::class)->write($driver->id, now()->addSeconds(5)->format('Y-m-d H:i:s.uP'));
        $this->assertEquals($start->addSeconds(45), $this->lastSeen($driver));
    }

    public function test_activity_survives_a_failed_tenant_request(): void
    {
        // Conta recém-criada, e-mail ainda não confirmado: o módulo responde 403 e a
        // transação do tenant é desfeita, mas o uso autenticado conta como atividade.
        $driver = $this->registerDriver(verified: false);
        $start = CarbonImmutable::parse('2026-10-18 15:00:00', 'UTC');
        $this->travelTo($start);

        $this->actingAsDriver($driver)->getJson('/api/v1/tenant-context')->assertForbidden();

        $this->assertEquals($start, $this->lastSeen($driver));
    }

    public function test_passive_requests_and_public_routes_do_not_count_as_activity(): void
    {
        $driver = $this->registerDriver();

        $this->actingAsDriver($driver)->withHeader(EnforceIdleTimeout::PASSIVE_HEADER, '1')->getJson('/api/v1/me')->assertOk();
        $this->get('/up')->assertOk();
        $this->getJson('/api/v1/legal/documents')->assertOk();

        $this->assertNull($this->lastSeen($driver));
    }

    public function test_admin_activity_is_not_counted(): void
    {
        $driver = $this->registerDriver();

        $this->asAdmin()->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.activity.active_now', 0)
            ->assertJsonPath('data.activity.active_today', 0)
            ->assertJsonPath('data.customers.accounts', 1);

        $this->assertNull($this->lastSeen($driver));
    }

    public function test_active_now_uses_the_last_five_minutes(): void
    {
        $now = CarbonImmutable::parse('2026-10-18 15:00:00', 'UTC');
        $this->travelTo($now);
        $this->seen($this->registerDriver(), $now->subMinutes(4)->subSeconds(59));
        $this->seen($this->registerDriver(), $now->subMinutes(5));
        $this->seen($this->registerDriver(), $now->subMinutes(6));
        $this->registerDriver();
        $deleted = $this->registerDriver();
        $this->seen($deleted, $now->subMinute());
        DB::table('core.users')->where('id', $deleted->id)->update(['status' => 'deleted']);

        $this->asAdmin()->getJson('/api/v1/admin/overview')
            ->assertOk()
            ->assertJsonPath('data.activity.active_now', 1)
            ->assertJsonPath('data.activity.active_today', 3);
    }

    public function test_active_today_restarts_at_midnight_in_brasilia(): void
    {
        // 23:50 de Brasília (UTC-3) do dia 17 = 02:50 UTC do dia 18.
        $evening = CarbonImmutable::parse('2026-10-17 23:50:00', 'America/Sao_Paulo')->utc();
        $this->travelTo($evening);
        $this->seen($this->registerDriver(), CarbonImmutable::parse('2026-10-17 00:05:00', 'America/Sao_Paulo'));
        $this->seen($this->registerDriver(), CarbonImmutable::parse('2026-10-16 23:55:00', 'America/Sao_Paulo'));
        $late = $this->registerDriver();
        $this->seen($late, CarbonImmutable::parse('2026-10-17 23:00:00', 'America/Sao_Paulo'));

        $this->asAdmin()->getJson('/api/v1/admin/overview')->assertJsonPath('data.activity.active_today', 2);

        // 00:10 de Brasília do dia 18: o dia recomeça; ninguém usou desde 00h.
        $this->travelTo(CarbonImmutable::parse('2026-10-18 00:10:00', 'America/Sao_Paulo')->utc());
        $this->getJson('/api/v1/admin/overview')->assertJsonPath('data.activity.active_today', 0);

        $this->seen($late, CarbonImmutable::parse('2026-10-18 00:01:00', 'America/Sao_Paulo'));
        $this->getJson('/api/v1/admin/overview')->assertJsonPath('data.activity.active_today', 1);
    }

    public function test_account_detail_shows_phone_whatsapp_and_last_activity(): void
    {
        $mobile = $this->registerDriver();
        DB::table('core.users')->where('id', $mobile->id)->update(['phone' => '+5511912345678', 'last_seen_at' => '2026-10-18 15:04:00+00']);
        $landline = $this->registerDriver();
        DB::table('core.users')->where('id', $landline->id)->update(['phone' => '+551132345678']);
        $empty = $this->registerDriver();

        $this->asAdmin()->getJson("/api/v1/admin/accounts/{$mobile->id}")
            ->assertOk()
            ->assertJsonPath('data.phone', '+5511912345678')
            ->assertJsonPath('data.whatsapp_url', 'https://wa.me/5511912345678')
            ->assertJsonPath('data.last_seen_at', '2026-10-18T15:04:00Z');

        $this->getJson("/api/v1/admin/accounts/{$landline->id}")
            ->assertJsonPath('data.phone', '+551132345678')
            ->assertJsonPath('data.whatsapp_url', null);

        $this->getJson("/api/v1/admin/accounts/{$empty->id}")
            ->assertJsonPath('data.phone', null)
            ->assertJsonPath('data.whatsapp_url', null)
            ->assertJsonPath('data.last_seen_at', null);

        // Listagem compacta: sem telefone nem atividade.
        $row = collect($this->getJson('/api/v1/admin/accounts')->assertOk()->json('data'))->firstWhere('id', $mobile->id);
        $this->assertArrayNotHasKey('phone', $row);
        $this->assertArrayNotHasKey('last_seen_at', $row);
    }

    public function test_only_admins_see_contact_and_activity(): void
    {
        $driver = $this->registerDriver();

        $this->fromSpa()->getJson("/api/v1/admin/accounts/{$driver->id}")->assertUnauthorized();
        $this->getJson('/api/v1/admin/overview')->assertUnauthorized();

        $this->actingAsDriver($driver)->getJson("/api/v1/admin/accounts/{$driver->id}")->assertUnauthorized();
        $this->getJson('/api/v1/admin/overview')->assertUnauthorized();
    }

    public function test_runtime_role_cannot_call_admin_functions_without_grant_to_public(): void
    {
        $grantees = DB::select(
            "select distinct grantee from information_schema.routine_privileges
             where routine_schema = 'admin' and routine_name in ('account_contact', 'driver_activity')",
        );

        $this->assertNotContains('PUBLIC', array_column($grantees, 'grantee'));
    }

    public function test_export_and_data_copy_include_phone_and_last_activity(): void
    {
        $driver = $this->registerDriver();
        // 15:04 UTC = 12:04 de Brasília.
        DB::table('core.users')->where('id', $driver->id)->update(['phone' => '+5511912345678', 'last_seen_at' => '2026-10-18 15:04:00+00']);
        $this->travelTo(CarbonImmutable::parse('2026-10-18 15:04:30', 'UTC'));

        $export = json_decode($this->actingAsDriver($driver)->get('/api/v1/account/export')->assertOk()->streamedContent(), true);
        $this->assertSame('+5511912345678', $export['account']['phone']);
        $this->assertNotNull($export['account']['last_seen_at']);

        $document = app(PersonalDataDocument::class)->build($export, now()->toImmutable(), 'America/Sao_Paulo');
        $rows = array_column($document['account'], 1, 0);
        $this->assertSame('+5511912345678', $rows['Telefone/WhatsApp']);
        $this->assertSame('18/10/2026 12:04', $rows['Última atividade registrada']);

        $empty = $this->registerDriver();
        $export = json_decode($this->actingAsDriver($empty)->get('/api/v1/account/export')->streamedContent(), true);
        $rows = array_column(app(PersonalDataDocument::class)->build($export, now()->toImmutable(), 'America/Sao_Paulo')['account'], 1, 0);
        $this->assertSame('Não informado', $rows['Telefone/WhatsApp']);
    }

    public function test_account_deletion_removes_phone_and_last_activity(): void
    {
        config(['n1rota.privacy.erase_after_days' => 0, 'n1rota.privacy.auto_erase' => true]);
        $driver = $this->registerDriver();
        DB::table('core.users')->where('id', $driver->id)->update(['phone' => '+5511912345678', 'last_seen_at' => now()]);

        $this->actingAsDriver($driver)
            ->postJson('/api/v1/account/deletion-request', ['password' => UserFactory::DEFAULT_PASSWORD])
            ->assertAccepted();
        $token = null;
        Notification::assertSentTo($driver, ConfirmAccountDeletionNotification::class, function ($notification, $channels, $notifiable) use (&$token): bool {
            parse_str((string) parse_url($notification->toMail($notifiable)->actionUrl, PHP_URL_QUERY), $query);
            $token = $query['token'];

            return true;
        });
        $this->fromSpa()->postJson('/api/v1/auth/account-deletion/confirm', ['token' => $token])->assertOk();
        $this->artisan('n1rota:privacy:process-deletions')->assertSuccessful();

        $user = $driver->fresh();
        $this->assertNull($user->phone);
        $this->assertNull($user->last_seen_at);
    }

    private function asAdmin(): static
    {
        return $this->fromSpa()->actingAs($this->admin, 'admin');
    }

    private function seen(User $user, CarbonImmutable $at): void
    {
        DB::table('core.users')->where('id', $user->id)->update(['last_seen_at' => $at->utc()->format('Y-m-d H:i:sP')]);
    }

    private function lastSeen(User $user): ?CarbonImmutable
    {
        $value = DB::table('core.users')->where('id', $user->id)->value('last_seen_at');

        return $value === null ? null : CarbonImmutable::parse($value)->utc();
    }

    /** @return array<string, string> */
    private function signup(string $email, ?string $phone = null): array
    {
        return array_filter([
            'name' => 'Motorista Teste',
            'email' => $email,
            'password' => 'SenhaForte2026',
            'password_confirmation' => 'SenhaForte2026',
            'profile_type' => ProfileType::Owner->value,
            'phone' => $phone,
        ], fn ($value) => $value !== null);
    }
}
