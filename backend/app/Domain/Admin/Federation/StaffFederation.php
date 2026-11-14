<?php

namespace App\Domain\Admin\Federation;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Models\AdminUser;
use App\Http\ApiProblem;
use App\Http\Middleware\EnforceIdleTimeout;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Entrada da equipe Nissitech pela Central, sem segunda senha (IAM-01, v6.3 §59).
 *
 * Fluxo: "Abrir no administrativo" na Central → start (state e verifier PKCE por tentativa, só no
 * servidor) → autorização na Central com a sessão de lá → callback (state de uso único) → troca do
 * code no backend → GET /api/v1/staff/me → conta local pelo vínculo explícito issuer + subject →
 * sessão regenerada → destino interno da allowlist. O token de 5 minutos não é guardado.
 *
 * Primeira entrada de uma identidade: a própria pessoa confirma a conta local uma vez (e-mail e
 * senha do painel); o e-mail sozinho nunca vincula. Depois disso, nenhuma senha é pedida.
 *
 * Sessão federada: permissões efetivas = papel local ∩ concessão da Central (o proprietário da Central
 * não vira proprietário aqui). Revalidação pela credencial de máquina (HMAC da integração) a cada
 * 60 s e antes de toda ação sensível; resposta inativa, aviso de encerramento ou falha de
 * revalidação depois da janela encerram a sessão federada. Sessões dos motoristas não são tocadas.
 */
final class StaffFederation
{
    public const SESSION = 'staff_federation';

    private const ATTEMPTS = 'staff_sso_attempts';

    private const PENDING = 'staff_sso_pending_link';

    private const ATTEMPT_TTL = 600;

    private const MAX_ATTEMPTS = 5;

    /** Destinos internos aceitos (prefixos do painel). */
    private const DESTINATIONS = ['/admin'];

    public function __construct(private readonly AdminAudit $audit) {}

    public static function configured(): bool
    {
        $c = config('n1rota.central');

        return ($c['url'] ?? '') !== '' && ($c['oauth_client_id'] ?? '') !== '' && ($c['oauth_client_secret'] ?? '') !== ''
            && ($c['oauth_redirect_uri'] ?? '') !== '' && ($c['key_id'] ?? '') !== '' && ($c['secret'] ?? '') !== '';
    }

    public static function destination(?string $value): string
    {
        $value = (string) $value;
        foreach (self::DESTINATIONS as $prefix) {
            if (($value === $prefix || str_starts_with($value, $prefix.'/') || str_starts_with($value, $prefix.'?'))
                && preg_match('~^/[A-Za-z0-9/_\-.?=&%]*$~', $value) === 1 && ! str_contains($value, '//')) {
                return $value;
            }
        }

        return '/admin';
    }

    /** URL de autorização na Central para uma nova tentativa. */
    public function start(Request $request, ?string $destination): string
    {
        if (! self::configured()) {
            throw new HttpException(503, 'O acesso pela Nissitech Central não está configurado neste ambiente.');
        }
        $state = Str::random(40);
        $verifier = Str::random(64);
        $attempts = array_filter((array) $request->session()->get(self::ATTEMPTS, []), fn ($a) => is_array($a) && ($a['at'] ?? 0) > now()->getTimestamp() - self::ATTEMPT_TTL);
        $attempts[$state] = ['verifier' => $verifier, 'destination' => self::destination($destination), 'at' => now()->getTimestamp()];
        $request->session()->put(self::ATTEMPTS, array_slice($attempts, -self::MAX_ATTEMPTS, null, true));

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $browserBase = (string) config('n1rota.central.public_url') !== '' ? (string) config('n1rota.central.public_url') : (string) config('n1rota.central.url');

        return $browserBase.'/oauth/authorize?'.http_build_query([
            'client_id' => config('n1rota.central.oauth_client_id'), 'redirect_uri' => config('n1rota.central.oauth_redirect_uri'),
            'response_type' => 'code', 'scope' => 'staff', 'state' => $state, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Callback: devolve o caminho interno para onde o navegador vai (destino, vínculo ou login com o
     * motivo da recusa).
     */
    public function callback(Request $request): string
    {
        $state = (string) $request->query('state', '');
        $attempts = (array) $request->session()->get(self::ATTEMPTS, []);
        $attempt = $attempts[$state] ?? null;
        unset($attempts[$state]);
        $request->session()->put(self::ATTEMPTS, $attempts);
        if ($state === '' || ! is_array($attempt) || ($attempt['at'] ?? 0) <= now()->getTimestamp() - self::ATTEMPT_TTL) {
            $this->audit->record(null, 'admin.federated_login_refused', details: ['reason' => 'state_invalid']);

            return '/admin?sso=state_invalid';
        }
        if ($request->query('error') !== null || ! is_string($request->query('code'))) {
            $this->audit->record(null, 'admin.federated_login_refused', details: ['reason' => 'authorization_denied']);

            return '/admin?sso=denied';
        }

        $me = $this->exchange((string) $request->query('code'), (string) $attempt['verifier']);
        if ($me === null) {
            $this->audit->record(null, 'admin.federated_login_refused', details: ['reason' => 'exchange_failed']);

            return '/admin?sso=exchange_failed';
        }

        $identity = DB::table('core.staff_identities')->where('issuer', $me['issuer'])->where('subject', $me['subject'])->whereNull('revoked_at')->first();
        $admin = $identity === null ? null : AdminUser::query()->find($identity->admin_user_id);
        if ($admin === null) {
            $request->session()->put(self::PENDING, $me + ['destination' => $attempt['destination'], 'expires_at' => now()->getTimestamp() + self::ATTEMPT_TTL]);

            return '/admin/vincular-central';
        }
        if (! $admin->isActive()) {
            $this->audit->record($admin, 'admin.federated_login_refused', details: ['reason' => 'local_account_disabled']);

            return '/admin?sso=account_disabled';
        }
        $this->login($request, $admin, $me);

        return (string) $attempt['destination'];
    }

    /** @return array<string, mixed>|null */
    public function pending(Request $request): ?array
    {
        $pending = $request->session()->get(self::PENDING);

        return is_array($pending) && ($pending['expires_at'] ?? 0) > now()->getTimestamp() ? $pending : null;
    }

    /** Confirmação única da conta local para uma identidade da Central ainda sem vínculo. */
    public function link(Request $request, string $email, string $password): string
    {
        $pending = $this->pending($request);
        if ($pending === null) {
            throw new ApiProblem(422, 'link_expired', 'O pedido de vínculo expirou. Volte à Central e abra o administrativo de novo.');
        }
        $guard = Auth::guard('admin');
        $credentials = ['email' => mb_strtolower(trim($email)), 'password' => $password];
        $admin = $guard->getProvider()->retrieveByCredentials(['email' => $credentials['email']]);
        if (! $admin instanceof AdminUser || ! $admin->isActive() || ! $guard->getProvider()->validateCredentials($admin, $credentials)) {
            $this->audit->record(null, 'admin.staff_identity_link_failed', details: ['subject' => $pending['subject']]);

            throw new ApiProblem(422, 'invalid_credentials', 'E-mail ou senha do painel incorretos.');
        }
        $already = DB::table('core.staff_identities')->where('issuer', $pending['issuer'])->where('admin_user_id', $admin->getKey())->whereNull('revoked_at')->first();
        if ($already !== null && $already->subject !== $pending['subject']) {
            throw new ApiProblem(409, 'account_already_linked', 'Esta conta do painel já está vinculada a outra pessoa da Central.');
        }
        if ($already === null) {
            DB::table('core.staff_identities')->insert(['id' => (string) Str::uuid7(), 'issuer' => $pending['issuer'], 'subject' => $pending['subject'],
                'admin_user_id' => $admin->getKey(), 'linked_via' => 'local_password_confirmation', 'linked_at' => CarbonImmutable::now('UTC')]);
            $this->audit->record($admin, 'admin.staff_identity_linked', details: ['issuer' => $pending['issuer'], 'subject' => $pending['subject']]);
        }
        $request->session()->forget(self::PENDING);
        $this->login($request, $admin, $pending);

        return self::destination((string) ($pending['destination'] ?? '/admin'));
    }

    /** @param array<string, mixed> $me */
    private function login(Request $request, AdminUser $admin, array $me): void
    {
        Auth::guard('admin')->login($admin);
        $request->session()->regenerate();
        EnforceIdleTimeout::touch($request, 'admin');
        $now = CarbonImmutable::now('UTC');
        $request->session()->put(self::SESSION, ['federation_id' => $me['federation_id'], 'subject' => $me['subject'], 'issuer' => $me['issuer'],
            'name' => $me['name'] ?? null, 'grant_version' => $me['grant_version'], 'permissions' => $me['permissions'], 'verified_at' => $now->getTimestamp()]);
        DB::table('core.staff_federated_sessions')->insertOrIgnore(['federation_id' => $me['federation_id'], 'issuer' => $me['issuer'], 'subject' => $me['subject'],
            'admin_user_id' => $admin->getKey(), 'grant_version' => $me['grant_version'], 'permissions' => json_encode($me['permissions']), 'started_at' => $now, 'verified_at' => $now]);
        $admin->forceFill(['last_login_at' => $now])->save();
        $this->audit->record($admin, 'admin.federated_login', details: ['federation_id' => $me['federation_id'], 'grant_version' => $me['grant_version']]);
    }

    /** @return array<string, mixed>|null identidade validada ou null (falha registrada sem segredos) */
    private function exchange(string $code, string $verifier): ?array
    {
        $c = config('n1rota.central');
        try {
            $token = Http::asForm()->acceptJson()->timeout((int) $c['timeout_seconds'])->post($c['url'].'/oauth/token', [
                'grant_type' => 'authorization_code', 'client_id' => $c['oauth_client_id'], 'client_secret' => $c['oauth_client_secret'],
                'redirect_uri' => $c['oauth_redirect_uri'], 'code_verifier' => $verifier, 'code' => $code,
            ]);
            if (! $token->successful() || ! is_string($token->json('access_token'))) {
                Log::warning('central_sso_exchange_refused', ['status' => $token->status(), 'error' => $token->json('error')]);

                return null;
            }
            $me = Http::acceptJson()->withToken((string) $token->json('access_token'))->timeout((int) $c['timeout_seconds'])->get($c['url'].'/api/v1/staff/me');
        } catch (ConnectionException) {
            Log::warning('central_sso_unreachable');

            return null;
        }
        $body = $me->json();
        $valid = $me->successful() && is_array($body) && is_string($body['subject'] ?? null) && is_string($body['federation_id'] ?? null)
            && ($body['issuer'] ?? null) === $c['issuer'] && ($body['product'] ?? null) === $c['product_id'] && ($body['environment'] ?? null) === $c['environment']
            && in_array('staff', (array) ($body['scopes'] ?? []), true) && is_int($body['grant_version'] ?? null) && is_array($body['permissions'] ?? null);
        if (! $valid) {
            Log::warning('central_sso_identity_rejected', ['status' => $me->status()]);

            return null;
        }

        return ['subject' => $body['subject'], 'issuer' => $body['issuer'], 'federation_id' => $body['federation_id'], 'grant_version' => $body['grant_version'],
            'permissions' => array_values(array_filter($body['permissions'], 'is_string')), 'name' => is_string($body['name'] ?? null) ? $body['name'] : null];
    }

    /** @return array<string, mixed>|null */
    public static function current(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }
        $f = $request->session()->get(self::SESSION);

        return is_array($f) ? $f : null;
    }

    /**
     * Revalidação (middleware). Sessão de senha local: nada a fazer. Federada: encerrada pelo aviso
     * da Central, conferida a cada 60 s e antes de ação sensível.
     */
    public function revalidate(Request $request, bool $sensitive): void
    {
        $f = self::current($request);
        if ($f === null) {
            return;
        }
        $row = DB::table('core.staff_federated_sessions')->where('federation_id', $f['federation_id'])->first();
        if ($row === null || $row->ended_at !== null) {
            $this->end($request, $f, $row?->end_reason ?? 'unknown');
        }
        $age = now()->getTimestamp() - (int) $f['verified_at'];
        if (! $sensitive && $age < (int) config('n1rota.central.revalidate_seconds', 60)) {
            return;
        }
        $result = $this->verify($f);
        if ($result === null) {
            if ($sensitive && $age < (int) config('n1rota.central.revalidate_seconds', 60)) {
                throw new ApiProblem(503, 'federation_unverifiable', 'Não foi possível confirmar seu acesso na Nissitech Central agora. Tente de novo em instantes.');
            }
            $this->end($request, $f, 'revalidation_failed');
        }
        if (($result['active'] ?? false) !== true) {
            $this->end($request, $f, is_string($result['reason'] ?? null) ? $result['reason'] : 'inactive');
        }
        $f['verified_at'] = now()->getTimestamp();
        $f['grant_version'] = (int) $result['grant_version'];
        $f['permissions'] = array_values(array_filter((array) $result['permissions'], 'is_string'));
        $request->session()->put(self::SESSION, $f);
        DB::table('core.staff_federated_sessions')->where('federation_id', $f['federation_id'])
            ->update(['verified_at' => CarbonImmutable::now('UTC'), 'grant_version' => $f['grant_version'], 'permissions' => json_encode($f['permissions'])]);
    }

    /** @param array<string, mixed> $f */
    private function verify(array $f): ?array
    {
        $c = config('n1rota.central');
        $body = json_encode(['federation_id' => $f['federation_id'], 'subject' => $f['subject']], JSON_THROW_ON_ERROR);
        $ts = (string) now()->getTimestamp();
        try {
            $response = Http::timeout(5)->withHeaders([
                'X-Nissitech-Key-Id' => $c['key_id'], 'X-Nissitech-Timestamp' => $ts,
                'X-Nissitech-Signature' => 'sha256='.hash_hmac('sha256', $ts.'.'.$body, (string) $c['secret']),
            ])->withBody($body, 'application/json')->acceptJson()->post($c['url'].'/api/v1/integrations/products/'.$c['product_id'].'/staff/verify');
        } catch (ConnectionException) {
            return null;
        } catch (Throwable $e) {
            Log::warning('central_staff_verify_error', ['exception' => $e::class]);

            return null;
        }
        if ($response->status() === 404) {
            return ['active' => false, 'reason' => 'unknown_federation'];
        }

        return $response->successful() && is_array($response->json()) ? $response->json() : null;
    }

    /** @param array<string, mixed> $f */
    private function end(Request $request, array $f, string $reason): never
    {
        DB::table('core.staff_federated_sessions')->where('federation_id', $f['federation_id'])->whereNull('ended_at')
            ->update(['ended_at' => CarbonImmutable::now('UTC'), 'end_reason' => mb_substr($reason, 0, 40)]);
        $admin = Auth::guard('admin')->user();
        $this->audit->record($admin instanceof AdminUser ? $admin : null, 'admin.federated_session_ended', details: ['federation_id' => $f['federation_id'], 'reason' => $reason]);
        Auth::guard('admin')->logout();
        $request->session()->forget(self::SESSION);
        $request->session()->regenerateToken();

        throw new ApiProblem(401, 'federation_ended', 'Seu acesso pela Nissitech Central terminou. Abra o administrativo de novo pela Central.');
    }

    /** Permissões efetivas: papel local, e com acesso federado só a interseção com a concessão. */
    public static function can(Request $request, AdminUser $admin, AdminPermission $permission): bool
    {
        return in_array($permission, self::permissions($request, $admin), true);
    }

    /** @return list<AdminPermission> */
    public static function permissions(Request $request, AdminUser $admin): array
    {
        $local = $admin->role->permissions();
        $f = self::current($request);
        if ($f === null) {
            return $local;
        }
        $granted = (array) ($f['permissions'] ?? []);

        return array_values(array_filter($local, fn (AdminPermission $p) => in_array($p->value, $granted, true)));
    }

    /**
     * Aviso de encerramento vindo da Central (staff.federation_ended), assinado com a credencial da
     * integração. Deduplicado por event_id; a sessão do navegador é encerrada na próxima requisição.
     *
     * @param  array<string, string>  $headers  em minúsculas
     * @return array{status: string}
     */
    public function receive(string $rawBody, array $headers): array
    {
        $secret = (string) config('n1rota.central.secret');
        $keyId = (string) config('n1rota.central.key_id');
        $ts = (string) ($headers['x-nissitech-timestamp'] ?? '');
        $valid = $secret !== '' && $keyId !== '' && hash_equals($keyId, (string) ($headers['x-nissitech-key-id'] ?? ''))
            && preg_match('/^\d{9,12}$/', $ts) === 1 && abs(now()->getTimestamp() - (int) $ts) <= (int) config('n1rota.central.window_seconds', 300)
            && hash_equals('sha256='.hash_hmac('sha256', $ts.'.'.$rawBody, $secret), (string) ($headers['x-nissitech-signature'] ?? ''));
        if (! $valid) {
            throw new HttpException(401, 'Credencial ou assinatura inválida.');
        }
        $p = json_decode($rawBody, true);
        if (! is_array($p) || ($p['type'] ?? null) !== 'staff.federation_ended' || ! Str::isUuid($p['event_id'] ?? null) || ! Str::isUuid($p['federation_id'] ?? null)) {
            throw new HttpException(422, 'Aviso da Central fora do contrato.');
        }
        $hash = hash('sha256', $rawBody);
        $previous = DB::table('core.staff_federation_events')->where('event_id', $p['event_id'])->first();
        if ($previous !== null) {
            if (trim((string) $previous->payload_hash) !== $hash) {
                throw new HttpException(409, 'Este event_id já foi recebido com outro conteúdo.');
            }

            return ['status' => 'duplicate'];
        }
        DB::transaction(function () use ($p, $hash) {
            DB::table('core.staff_federation_events')->insertOrIgnore(['event_id' => $p['event_id'], 'payload_hash' => $hash, 'federation_id' => $p['federation_id'], 'received_at' => CarbonImmutable::now('UTC')]);
            DB::table('core.staff_federated_sessions')->where('federation_id', $p['federation_id'])->whereNull('ended_at')
                ->update(['ended_at' => CarbonImmutable::now('UTC'), 'end_reason' => mb_substr((string) ($p['reason'] ?? 'central_notice'), 0, 40)]);
        });

        return ['status' => 'applied'];
    }
}
