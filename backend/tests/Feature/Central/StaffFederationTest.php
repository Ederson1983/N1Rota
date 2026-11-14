<?php

namespace Tests\Feature\Central;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Acesso da equipe pela Nissitech Central (IAM-01, v6.3 §59), lado do produto: início com state e
 * PKCE S256 por tentativa, callback de uso único, troca do code e staff/me no backend, vínculo
 * explícito confirmado pela própria pessoa (nunca pelo e-mail), permissões = papel local ∩
 * concessão, revalidação pela credencial de máquina em até 60 s e antes de ação sensível, e aviso
 * de encerramento assinado. A Central é simulada por Http::fake (contrato de docs/central).
 */
final class StaffFederationTest extends TestCase
{
    use RefreshTestDatabase;

    private const SECRET = 'whsec_teste_da_integracao_com_a_central';

    private const PASSWORD = 'senha-do-painel-123';

    private AdminUser $manager;

    private string $subject;

    private string $federation;

    /** @var list<string> */
    private array $grantPermissions = ['write_notes'];

    private ?array $verifyResponse = null;

    private bool $centralDown = false;

    private string $issuer = 'https://central.exemplo';

    /** @var list<HttpRequest> */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'n1rota.central.url' => 'https://central.exemplo', 'n1rota.central.key_id' => 'pk_n1rota_sandbox_teste', 'n1rota.central.secret' => self::SECRET,
            'n1rota.central.environment' => 'sandbox', 'n1rota.central.issuer' => 'https://central.exemplo',
            'n1rota.central.oauth_client_id' => '01a1d000-0000-7000-8000-000000000001', 'n1rota.central.oauth_client_secret' => 'segredo-do-cliente',
            'n1rota.central.oauth_redirect_uri' => 'http://localhost/api/v1/admin/sso/callback',
        ]);
        $this->manager = AdminUser::create(['name' => 'Mário', 'email' => 'mario@nissitech.test', 'password' => self::PASSWORD, 'role' => AdminRole::Manager]);
        $this->subject = (string) Str::uuid();
        $this->federation = (string) Str::uuid();
        Http::fake(function (HttpRequest $request) {
            $this->calls[] = $request;
            if ($this->centralDown) {
                throw new ConnectionException('fora do ar');
            }

            return match (true) {
                str_ends_with($request->url(), '/oauth/token') => Http::response(['token_type' => 'Bearer', 'expires_in' => 300, 'access_token' => 'token-de-handoff']),
                str_ends_with($request->url(), '/api/v1/staff/me') => Http::response(['subject' => $this->subject, 'issuer' => $this->issuer, 'product' => 'n1rota',
                    'environment' => 'sandbox', 'federation_id' => $this->federation, 'grant_version' => 1, 'scopes' => ['staff'], 'permissions' => $this->grantPermissions,
                    'name' => 'Ana Central', 'revalidate_within_seconds' => 60]),
                str_contains($request->url(), '/staff/verify') => Http::response($this->verifyResponse ?? ['active' => true, 'federation_id' => $this->federation,
                    'subject' => $this->subject, 'grant_version' => 1, 'permissions' => $this->grantPermissions]),
                default => Http::response([], 404),
            };
        });
    }

    /** @return array{0: string, 1: array<string, string>} URL de autorização e seus parâmetros */
    private function start(string $destination = '/admin/suporte?protocolo=N1R-1'): array
    {
        $response = $this->get('/api/v1/admin/sso/start?destino='.rawurlencode($destination))->assertRedirect();
        $url = (string) $response->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);

        return [$url, $params];
    }

    private function ssoCallback(array $params): TestResponse
    {
        return $this->get('/api/v1/admin/sso/callback?'.http_build_query($params));
    }

    private function enter(): TestResponse
    {
        [, $params] = $this->start();

        return $this->ssoCallback(['code' => 'codigo-da-central', 'state' => $params['state']]);
    }

    private function linkIdentity(): void
    {
        DB::table('core.staff_identities')->insert(['id' => (string) Str::uuid7(), 'issuer' => $this->issuer, 'subject' => $this->subject,
            'admin_user_id' => $this->manager->id, 'linked_via' => 'local_password_confirmation', 'linked_at' => now()]);
    }

    private function staffEvent(array $payload, ?string $secret = null): TestResponse
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $ts = (string) now()->getTimestamp();

        return $this->call('POST', '/api/v1/integrations/central/staff-events', server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_NISSITECH_KEY_ID' => 'pk_n1rota_sandbox_teste',
            'HTTP_X_NISSITECH_TIMESTAMP' => $ts, 'HTTP_X_NISSITECH_SIGNATURE' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, $secret ?? self::SECRET),
        ], content: $body);
    }

    public function test_start_uses_pkce_s256_and_a_state_per_attempt_with_internal_destination_only(): void
    {
        [$url, $params] = $this->start();
        $this->assertStringStartsWith('https://central.exemplo/oauth/authorize?', $url);
        $this->assertSame(['code', 'staff', 'S256', 'http://localhost/api/v1/admin/sso/callback'], [$params['response_type'], $params['scope'], $params['code_challenge_method'], $params['redirect_uri']]);
        $attempts = session('staff_sso_attempts');
        $verifier = $attempts[$params['state']]['verifier'];
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $params['code_challenge']);
        $this->assertSame('/admin/suporte?protocolo=N1R-1', $attempts[$params['state']]['destination']);
        // Verifier só no servidor; nunca na URL.
        $this->assertStringNotContainsString($verifier, $url);

        [, $other] = $this->start('https://atacante.exemplo/roubo');
        $this->assertNotSame($params['state'], $other['state']);
        $this->assertSame('/admin', session('staff_sso_attempts')[$other['state']]['destination']);
        $this->start('//atacante.exemplo');
        $this->assertSame(['/admin/suporte?protocolo=N1R-1', '/admin', '/admin'], array_values(array_map(fn ($a) => $a['destination'], session('staff_sso_attempts'))));
    }

    public function test_first_entry_links_explicitly_then_enters_without_second_password(): void
    {
        $this->enter()->assertRedirect('/admin/vincular-central');
        // Sem vínculo, nenhuma sessão do painel; e-mail da Central não vincula nada.
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertUnauthorized();
        $this->fromSpa()->getJson('/api/v1/admin/sso/pending')->assertOk()->assertJsonPath('data.name', 'Ana Central');

        $token = collect($this->calls)->first(fn (HttpRequest $r) => str_ends_with($r->url(), '/oauth/token'));
        $this->assertSame(['authorization_code', '01a1d000-0000-7000-8000-000000000001', 'segredo-do-cliente', 'codigo-da-central'], [$token['grant_type'], $token['client_id'], $token['client_secret'], $token['code']]);
        $this->assertSame(64, strlen($token['code_verifier']));
        $me = collect($this->calls)->first(fn (HttpRequest $r) => str_ends_with($r->url(), '/api/v1/staff/me'));
        $this->assertSame('Bearer token-de-handoff', $me->header('Authorization')[0]);

        $this->fromSpa()->postJson('/api/v1/admin/sso/link', ['email' => 'mario@nissitech.test', 'password' => 'errada'])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_credentials');
        $this->fromSpa()->postJson('/api/v1/admin/sso/link', ['email' => 'mario@nissitech.test', 'password' => self::PASSWORD])->assertOk()->assertJsonPath('data.destination', '/admin/suporte?protocolo=N1R-1');

        // Interseção: gestor local com concessão só de observações.
        $profile = $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk();
        $this->assertSame(['write_notes'], $profile->json('data.permissions'));
        $this->assertFalse($profile->json('data.can_manage_accounts'));
        $this->assertSame('Ana Central', $profile->json('data.federated.central_name'));
        $this->assertSame(1, DB::table('core.staff_identities')->where('subject', $this->subject)->where('admin_user_id', $this->manager->id)->count());

        // Próxima entrada: direto ao destino, sem senha.
        $this->fromSpa()->postJson('/api/v1/admin/auth/logout')->assertNoContent();
        $this->federation = (string) Str::uuid();
        $this->enter()->assertRedirect('/admin/suporte?protocolo=N1R-1');
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk()->assertJsonPath('data.email', 'mario@nissitech.test');
        $this->assertSame(['admin.staff_identity_linked', 'admin.federated_login', 'admin.logout', 'admin.federated_login'],
            DB::table('core.admin_audit_log')->where('action', 'like', 'admin.%')->where('action', '<>', 'admin.staff_identity_link_failed')->orderBy('created_at')->orderBy('id')->pluck('action')->all());
    }

    public function test_callback_refuses_reused_or_unknown_state_denial_and_foreign_identity(): void
    {
        $this->linkIdentity();
        [, $params] = $this->start();
        $this->ssoCallback(['code' => 'codigo', 'state' => 'estado-forjado'])->assertRedirect('/admin?sso=state_invalid');
        $this->ssoCallback(['code' => 'codigo', 'state' => $params['state']])->assertRedirect('/admin/suporte?protocolo=N1R-1');
        $this->ssoCallback(['code' => 'codigo', 'state' => $params['state']])->assertRedirect('/admin?sso=state_invalid');

        [, $params] = $this->start();
        $this->ssoCallback(['error' => 'access_denied', 'state' => $params['state']])->assertRedirect('/admin?sso=denied');
        // Emissor diferente do configurado: recusado mesmo com subject conhecido.
        $this->issuer = 'https://outra-central.exemplo';
        [, $params] = $this->start();
        $this->ssoCallback(['code' => 'codigo', 'state' => $params['state']])->assertRedirect('/admin?sso=exchange_failed');
        // Conta local desativada: sem entrada.
        $this->issuer = 'https://central.exemplo';
        $this->manager->forceFill(['status' => 'disabled'])->save();
        [, $params] = $this->start();
        $this->ssoCallback(['code' => 'codigo', 'state' => $params['state']])->assertRedirect('/admin?sso=account_disabled');
    }

    public function test_revalidation_and_central_notice_end_only_the_federated_session(): void
    {
        $this->linkIdentity();
        $this->enter()->assertRedirect();
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk();
        $verifies = fn () => collect($this->calls)->filter(fn (HttpRequest $r) => str_contains($r->url(), '/staff/verify'))->count();
        $this->assertSame(0, $verifies());

        // Ação sensível revalida antes; a concessão nova (sem observações) bloqueia a ação.
        $target = ['target_type' => 'account', 'target_id' => (string) Str::uuid(), 'body' => 'Contato feito pela equipe.'];
        $this->verifyResponse = ['active' => true, 'federation_id' => $this->federation, 'subject' => $this->subject, 'grant_version' => 2, 'permissions' => []];
        $this->fromSpa()->postJson('/api/v1/admin/notes', $target)->assertForbidden();
        $this->assertSame(1, $verifies());
        $verify = collect($this->calls)->last(fn (HttpRequest $r) => str_contains($r->url(), '/staff/verify'));
        $ts = $verify->header('X-Nissitech-Timestamp')[0];
        $this->assertTrue(hash_equals('sha256='.hash_hmac('sha256', $ts.'.'.$verify->body(), self::SECRET), $verify->header('X-Nissitech-Signature')[0]));
        $this->assertSame(['federation_id' => $this->federation, 'subject' => $this->subject], json_decode($verify->body(), true));

        // Central fora do ar: leitura dentro da janela segue; ação sensível é recusada sem encerrar.
        $this->centralDown = true;
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk();
        $this->fromSpa()->postJson('/api/v1/admin/notes', $target)->assertStatus(503)->assertJsonPath('error.code', 'federation_unverifiable');
        // Depois da janela sem conseguir revalidar: sessão federada bloqueada.
        $this->travel(61)->seconds();
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertUnauthorized()->assertJsonPath('error.code', 'federation_ended');
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertUnauthorized();
        $this->assertSame('revalidation_failed', DB::table('core.staff_federated_sessions')->where('federation_id', $this->federation)->value('end_reason'));

        // Nova entrada; concessão revogada na Central vira 401 na revalidação periódica.
        $this->centralDown = false;
        $this->verifyResponse = null;
        $this->federation = (string) Str::uuid();
        $this->enter()->assertRedirect();
        $this->travel(61)->seconds();
        $this->verifyResponse = ['active' => false, 'federation_id' => $this->federation, 'reason' => 'grant_revoked'];
        $this->fromSpa()->getJson('/api/v1/admin/accounts')->assertUnauthorized()->assertJsonPath('error.code', 'federation_ended');

        // Aviso assinado da Central: deduplicado e aplicado na próxima requisição.
        $this->verifyResponse = null;
        $this->federation = (string) Str::uuid();
        $this->enter()->assertRedirect();
        $event = ['event_id' => (string) Str::uuid(), 'type' => 'staff.federation_ended', 'federation_id' => $this->federation, 'subject' => $this->subject, 'reason' => 'central_logout'];
        $this->staffEvent($event, 'segredo-errado')->assertUnauthorized();
        $this->staffEvent($event)->assertOk()->assertJsonPath('status', 'applied');
        $this->staffEvent($event)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->staffEvent(['reason' => 'outro'] + $event)->assertStatus(409);
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertUnauthorized()->assertJsonPath('error.code', 'federation_ended');

        // Sessão por senha local não depende da Central.
        $this->centralDown = true;
        $calls = count($this->calls);
        $this->fromSpa()->postJson('/api/v1/admin/auth/login', ['email' => 'mario@nissitech.test', 'password' => self::PASSWORD])->assertOk()->assertJsonPath('data.federated', null);
        $this->travel(120)->seconds();
        $this->fromSpa()->getJson('/api/v1/admin/me')->assertOk();
        $this->assertSame($calls, count($this->calls));
    }
}
