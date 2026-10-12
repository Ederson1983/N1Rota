<?php

namespace App\Http;

use RuntimeException;

/**
 * Erro de domínio com código estável para o SPA (envelope de ApiErrorResponse).
 * A mensagem é exibível ao motorista e nunca revela dados de outras contas.
 */
final class ApiProblem extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function emailNotVerified(): self
    {
        return new self(403, 'email_not_verified', 'Confirme seu e-mail para continuar. Enviamos um link para a sua caixa de entrada.');
    }

    public static function invalidVerificationLink(): self
    {
        return new self(422, 'invalid_verification_link', 'Link de confirmação inválido ou expirado. Solicite um novo.');
    }

    public static function sessionInvalid(): self
    {
        return new self(401, 'session_invalid', 'Sua sessão foi encerrada. Entre novamente.');
    }
}
