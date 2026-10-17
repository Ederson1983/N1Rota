<?php

namespace Tests\Feature\Auth;

use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Rotas protegidas sem sessão: 401 em JSON mesmo sem "Accept: application/json"
 * (antes: 500 ao procurar a rota "login", inexistente). Com o cabeçalho, o
 * comportamento do SPA e do painel continua o mesmo.
 */
final class UnauthenticatedApiTest extends TestCase
{
    use RefreshTestDatabase;

    private const PROTECTED = ['/api/v1/me', '/api/v1/billing/subscription', '/api/v1/evaluation', '/api/v1/admin/me', '/api/v1/admin/accounts', '/api/v1/admin/evaluation'];

    public function test_without_json_accept_header_protected_routes_answer_401_json(): void
    {
        foreach (self::PROTECTED as $uri) {
            $this->withHeaders(['Accept' => 'text/html'])->get($uri)
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/json')
                ->assertJsonPath('error.code', 'unauthenticated');
        }

        $this->withHeaders(['Accept' => '*/*'])->post('/api/v1/admin/evaluation/grants', ['user_id' => 'x', 'days' => 15])
            ->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
    }

    public function test_with_json_accept_header_behaviour_is_unchanged(): void
    {
        foreach (self::PROTECTED as $uri) {
            $this->fromSpa()->getJson($uri)->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
        }
    }
}
