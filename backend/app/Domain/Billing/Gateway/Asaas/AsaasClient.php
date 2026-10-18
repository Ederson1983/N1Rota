<?php

namespace App\Domain\Billing\Gateway\Asaas;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use LogicException;

/**
 * Cliente HTTP mínimo da API v3 do Asaas (https://docs.asaas.com).
 *
 * Autenticação pelo cabeçalho "access_token" (chave da conta, só no ambiente).
 * NESTA FASE só o sandbox é aceito: qualquer outro endereço é recusado aqui,
 * antes de qualquer requisição, para que uma chave de produção nunca seja usada.
 * Nada do corpo das respostas é registrado em log (pode conter dados pessoais).
 */
final class AsaasClient
{
    public const SANDBOX_BASE_URL = 'https://api-sandbox.asaas.com';

    private const TIMEOUT_SECONDS = 15;

    private const RETRIES = 2;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = self::SANDBOX_BASE_URL,
    ) {
        if (rtrim($this->baseUrl, '/') !== self::SANDBOX_BASE_URL) {
            throw new LogicException('Integração Asaas liberada só para o sandbox nesta fase.');
        }
    }

    /** @return array<string, mixed> */
    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, fn (PendingRequest $http) => $http->get($path, $query));
    }

    /** @return array<string, mixed> */
    public function post(string $path, array $body = []): array
    {
        return $this->send('POST', $path, fn (PendingRequest $http) => $http->post($path, $body));
    }

    /** @return array<string, mixed> */
    public function put(string $path, array $body = []): array
    {
        return $this->send('PUT', $path, fn (PendingRequest $http) => $http->put($path, $body));
    }

    /** @return array<string, mixed> */
    public function delete(string $path): array
    {
        return $this->send('DELETE', $path, fn (PendingRequest $http) => $http->delete($path));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, callable $call): array
    {
        if ($this->apiKey === '') {
            throw new AsaasException('Chave da API do Asaas (sandbox) não configurada.');
        }

        $http = Http::baseUrl(rtrim($this->baseUrl, '/').'/v3')
            ->withHeaders(['access_token' => $this->apiKey, 'User-Agent' => 'N1Rota'])
            ->acceptJson()
            ->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            // Só falhas de comunicação são repetidas; erros de negócio (4xx) não.
            ->retry(self::RETRIES, 500, fn ($exception): bool => $exception instanceof ConnectionException, throw: false);

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw new AsaasException("{$method} {$path}: falha de comunicação com o Asaas.");
        }

        if ($response->successful()) {
            $data = $response->json();

            return is_array($data) ? $data : [];
        }

        // Só o código e a descrição do erro do Asaas; nunca o corpo inteiro.
        $errors = collect($response->json('errors') ?? [])
            ->map(fn ($error): string => trim(($error['code'] ?? '').' '.($error['description'] ?? '')))
            ->filter()
            ->implode('; ');

        throw new AsaasException("{$method} {$path} falhou (HTTP {$response->status()})".($errors !== '' ? ": {$errors}" : '.'), $response->status());
    }
}
