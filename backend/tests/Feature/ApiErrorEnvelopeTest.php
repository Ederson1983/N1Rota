<?php

namespace Tests\Feature;

use Illuminate\Support\Str;
use Tests\TestCase;

final class ApiErrorEnvelopeTest extends TestCase
{
    public function test_unknown_route_uses_stable_envelope(): void
    {
        $response = $this->fromSpa()->getJson('/api/v1/does-not-exist');

        $response->assertNotFound()
            ->assertJsonPath('error.code', 'not_found')
            ->assertJsonStructure(['error' => ['code', 'message', 'correlation_id']])
            ->assertHeader('X-Correlation-Id');
    }

    public function test_unsupported_method_uses_stable_envelope(): void
    {
        $this->fromSpa()
            ->putJson('/api/v1/auth/login')
            ->assertMethodNotAllowed()
            ->assertJsonPath('error.code', 'method_not_allowed');
    }

    public function test_correlation_id_is_generated_by_server(): void
    {
        $spoofed = '00000000-0000-0000-0000-000000000000';

        $response = $this->fromSpa()
            ->withHeader('X-Correlation-Id', $spoofed)
            ->getJson('/api/v1/me');

        $this->assertNotSame($spoofed, $response->headers->get('X-Correlation-Id'));
        $this->assertTrue(Str::isUuid($response->headers->get('X-Correlation-Id')));
    }
}
