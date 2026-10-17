<?php

namespace Tests\Feature\Sales;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/**
 * Beacon da página de vendas: sem consentimento nada é gravado; com ele, só
 * evento, página e UTMs saneadas. IP e navegador não chegam ao banco, e a
 * chave do limitador é um HMAC do IP (que vence e é removido do cache).
 */
final class BeaconPrivacyTest extends TestCase
{
    use RefreshTestDatabase;

    private const IP = '203.0.113.9';

    public function test_without_analytics_consent_nothing_is_recorded(): void
    {
        $this->beacon(['event' => 'landing_view', 'path' => '/produtos/n1rota/'])->assertStatus(202);
        $this->beacon(['event' => 'landing_view', 'consent' => 'advertising', 'path' => '/produtos/n1rota/'])->assertStatus(202);

        $this->assertSame(0, DB::table('sales.funnel_events')->count());
    }

    public function test_with_consent_only_event_path_and_clean_utms_are_stored(): void
    {
        $this->beacon([
            'event' => 'landing_view',
            'consent' => 'analytics',
            'path' => '/produtos/n1rota/',
            'utm' => ['utm_source' => 'Instagram', 'utm_campaign' => 'contato@exemplo.com', 'gclid' => 'abc123'],
            'email' => 'nao@deve.ir',
        ])->assertStatus(202);

        $row = DB::table('sales.funnel_events')->sole();
        $this->assertSame('landing_view', $row->event_name);
        $this->assertSame('/produtos/n1rota/', $row->path);
        $this->assertSame('instagram', $row->utm_source);
        $this->assertNull($row->utm_campaign, 'UTM com aparência de dado pessoal é descartada');

        // Nenhuma coluna para IP, navegador ou identificador do visitante.
        $columns = Schema::getColumnListing('sales.funnel_events');
        foreach (['ip', 'ip_address', 'ip_hash', 'user_agent', 'gclid', 'fbclid', 'email'] as $column) {
            $this->assertNotContains($column, $columns);
        }
        $this->assertStringNotContainsString(self::IP, json_encode(DB::table('sales.funnel_events')->get(), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('abc123', json_encode(DB::table('sales.funnel_events')->get(), JSON_THROW_ON_ERROR));
    }

    public function test_rate_limiter_key_is_an_hmac_of_the_ip(): void
    {
        $request = Request::create('/api/v1/sales/beacon', 'POST', server: ['REMOTE_ADDR' => self::IP]);
        $limit = RateLimiter::limiter('sales-beacon')($request);

        $this->assertStringNotContainsString(self::IP, $limit->key);
        $hmac = substr(hash_hmac('sha256', self::IP, (string) config('app.key')), 0, 32);
        $this->assertSame('sales-beacon|'.$hmac, $limit->key);
    }

    public function test_expired_cache_entries_are_pruned(): void
    {
        config(['cache.default' => 'database']);
        $table = config('cache.stores.database.table');
        DB::table($table)->insert([
            ['key' => 'limite-vencido', 'value' => '1', 'expiration' => time() - 10],
            ['key' => 'limite-valido', 'value' => '1', 'expiration' => time() + 600],
        ]);

        $this->artisan('n1rota:cache:prune-expired')->expectsOutputToContain('removidas: 1')->assertSuccessful();

        $this->assertSame(['limite-valido'], DB::table($table)->pluck('key')->all());
    }

    /** @param  array<string, mixed>  $payload */
    private function beacon(array $payload): TestResponse
    {
        return $this->call('POST', '/api/v1/sales/beacon', server: ['REMOTE_ADDR' => self::IP, 'CONTENT_TYPE' => 'text/plain', 'HTTP_USER_AGENT' => 'NavegadorDeTeste/1.0'], content: json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
