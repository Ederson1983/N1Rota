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

    public static function subscriptionInactive(): self
    {
        return new self(402, 'subscription_inactive', 'Sua assinatura não está ativa. Seus dados continuam disponíveis para consulta e exportação; novos lançamentos e alterações voltam com o pagamento confirmado.');
    }

    public static function billingUnavailable(): self
    {
        return new self(503, 'billing_unavailable', 'A contratação de planos ainda não está disponível.');
    }

    public static function providerUnavailable(): self
    {
        return new self(503, 'provider_unavailable', 'O provedor de pagamento desta assinatura não está disponível neste ambiente. Nada foi alterado; fale com o suporte.');
    }

    /** Erro do provedor de pagamento (sem detalhes internos ao usuário; o log técnico fica no servidor). */
    public static function providerError(): self
    {
        return new self(502, 'provider_error', 'O provedor de pagamento não concluiu a operação. Nada foi cobrado; tente novamente em instantes.');
    }

    public static function invalidWebhookSignature(): self
    {
        return new self(401, 'invalid_signature', 'Assinatura do webhook inválida.');
    }

    public static function sessionInvalid(): self
    {
        return new self(401, 'session_invalid', 'Sua sessão foi encerrada. Entre novamente.');
    }
}
