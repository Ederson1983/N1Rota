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
 * Separação sandbox × produção conferida aqui, antes de qualquer requisição:
 * - produção: só https://api.asaas.com e só chave de produção ($aact_prod_);
 * - sandbox: só https://api-sandbox.asaas.com e nunca chave de produção.
 * Só requisições idempotentes (GET, PUT, DELETE) são repetidas em falha de
 * comunicação; um POST nunca é reenviado (evita cliente, assinatura ou
 * cobrança em dobro). Nada do corpo das respostas vai para log.
 */
final class AsaasClient
{
    public const SANDBOX_BASE_URL = 'https://api-sandbox.asaas.com';

    public const PRODUCTION_BASE_URL = 'https://api.asaas.com';

    private const PRODUCTION_KEY_PREFIX = '$aact_prod_';

    private const TIMEOUT_SECONDS = 15;

    private const RETRIES = 2;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl = self::SANDBOX_BASE_URL,
        private readonly bool $production = false,
        private readonly bool $chargesEnabled = false,
    ) {
        $expected = $this->production ? self::PRODUCTION_BASE_URL : self::SANDBOX_BASE_URL;
        if (rtrim($this->baseUrl, '/') !== $expected) {
            throw new LogicException($this->production
                ? 'Asaas de produção: o endereço deve ser '.self::PRODUCTION_BASE_URL.'.'
                : 'Fora da produção o Asaas só aceita o sandbox ('.self::SANDBOX_BASE_URL.').');
        }

        $productionKey = str_starts_with($this->apiKey, self::PRODUCTION_KEY_PREFIX);
        if ($this->apiKey !== '' && $productionKey !== $this->production) {
            throw new LogicException($this->production
                ? 'Asaas de produção exige a chave de produção da conta (não a do sandbox).'
                : 'Chave de produção do Asaas recusada fora da produção.');
        }
    }

    public function isProduction(): bool
    {
        return $this->production;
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
        // Falha fechada, inclusive quando o cliente é usado fora do registry.
        // PUT pode reativar recorrência; POST inclui criação e estorno. GET e
        // DELETE permanecem disponíveis para consulta, conciliação e remoção.
        if ($this->production && ! $this->chargesEnabled && ! in_array($method, ['GET', 'DELETE'], true)) {
            throw new AsaasException('Cobranças reais desativadas: operação no Asaas não autorizada.');
        }

        if ($this->apiKey === '') {
            throw new AsaasException('Chave da API do Asaas não configurada.');
        }

        $http = Http::baseUrl(rtrim($this->baseUrl, '/').'/v3')
            ->withHeaders(['access_token' => $this->apiKey, 'User-Agent' => 'N1Rota'])
            ->acceptJson()
            ->asJson()
            ->timeout(self::TIMEOUT_SECONDS)
            // Só falhas de comunicação de requisições idempotentes são repetidas; erros de
            // negócio (4xx) e POST nunca (um POST repetido pode criar cobrança em dobro).
            ->retry($method === 'POST' ? 1 : self::RETRIES, 500, fn ($exception): bool => $exception instanceof ConnectionException, throw: false);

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
