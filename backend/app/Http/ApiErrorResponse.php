<?php

namespace App\Http;

use App\Domain\Tenancy\Exceptions\CrossTenantViolation;
use App\Domain\Tenancy\Exceptions\TenantContextUnavailable;
use App\Http\Middleware\AssignCorrelationId;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Envelope de erro estável da API (doc. mestre §8.1):
 * { "error": { "code", "message", "fields"?, "correlation_id" } }
 *
 * Mensagens são genéricas e nunca expõem dados de outro tenant, SQL ou
 * stack traces; o detalhe técnico fica apenas no log, ligado ao correlation_id.
 */
final class ApiErrorResponse
{
    /** Mensagens por status HTTP, exibíveis ao motorista. */
    private const HTTP_ERRORS = [
        400 => ['bad_request', 'A requisição não pôde ser interpretada.'],
        401 => ['unauthenticated', 'Sua sessão expirou ou você não está autenticado.'],
        403 => ['forbidden', 'Você não tem permissão para realizar esta operação.'],
        404 => ['not_found', 'O recurso solicitado não foi encontrado.'],
        405 => ['method_not_allowed', 'Operação não suportada para este recurso.'],
        409 => ['conflict', 'A operação conflita com o estado atual do recurso.'],
        419 => ['csrf_token_mismatch', 'Sua sessão de segurança expirou. Recarregue a página e tente novamente.'],
        429 => ['too_many_requests', 'Muitas tentativas em pouco tempo. Aguarde e tente novamente.'],
    ];

    private const INTERNAL_ERROR = ['internal_error', 'Ocorreu um erro inesperado. Tente novamente em instantes.'];

    public static function shouldHandle(Request $request): bool
    {
        return $request->is('api/*');
    }

    public static function from(Throwable $exception): JsonResponse
    {
        return match (true) {
            $exception instanceof ValidationException => self::make(
                422,
                'validation_failed',
                'Verifique os campos destacados.',
                $exception->errors(),
            ),
            $exception instanceof ApiProblem => self::make($exception->status, $exception->errorCode, $exception->getMessage()),
            $exception instanceof AuthenticationException => self::fromStatus(401),
            $exception instanceof TenantContextUnavailable => self::make(
                403,
                'tenant_context_unavailable',
                'Não foi possível identificar uma conta ativa vinculada ao seu acesso.',
            ),
            $exception instanceof CrossTenantViolation => self::fromStatus(403),
            $exception instanceof HttpExceptionInterface => self::fromHttpException($exception),
            default => self::make(500, ...self::INTERNAL_ERROR),
        };
    }

    private static function fromHttpException(HttpExceptionInterface $exception): JsonResponse
    {
        // Conflitos são lançados só pelo código do N1Rota, com mensagens escritas
        // para o usuário ("o cancelamento já foi solicitado"); os demais status
        // continuam com a mensagem genérica.
        $response = $exception->getStatusCode() === 409 && $exception->getMessage() !== ''
            ? self::make(409, self::HTTP_ERRORS[409][0], $exception->getMessage())
            : self::fromStatus($exception->getStatusCode());

        foreach ($exception->getHeaders() as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private static function fromStatus(int $status): JsonResponse
    {
        [$code, $message] = self::HTTP_ERRORS[$status] ?? ($status >= 500
            ? self::INTERNAL_ERROR
            : ['http_error', 'Não foi possível concluir a operação.']);

        return self::make($status, $code, $message);
    }

    /** @param  array<string, list<string>>|null  $fields */
    private static function make(int $status, string $code, string $message, ?array $fields = null): JsonResponse
    {
        $error = [
            'code' => $code,
            'message' => $message,
            'correlation_id' => Context::get(AssignCorrelationId::CONTEXT_KEY),
        ];

        if ($fields !== null) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $status);
    }
}
