<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\Actions\ResetUserPassword;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

use function Illuminate\Support\defer;

/**
 * Recuperação de senha sem enumeração de contas: a resposta é sempre a mesma
 * e o envio acontece depois da resposta, sem diferença de tempo perceptível.
 */
final class PasswordResetController extends Controller
{
    public const GENERIC_MESSAGE = 'Se houver uma conta com este e-mail, enviaremos as instruções para criar uma nova senha.';

    public function forgot(ForgotPasswordRequest $request): JsonResponse
    {
        $email = $request->email();

        defer(function () use ($email): void {
            $user = User::query()->where('email', $email)->first();

            // Contas suspensas não recebem link; o broker limita reenvios por conta.
            if ($user?->isActive()) {
                Password::broker()->sendResetLink(['email' => $email]);
            }
        });

        return response()->json(['data' => ['message' => self::GENERIC_MESSAGE]], 202);
    }

    public function reset(ResetPasswordRequest $request, ResetUserPassword $resetPassword): JsonResponse
    {
        $reset = $resetPassword->handle(
            email: $request->email(),
            token: $request->validated('token'),
            password: $request->validated('password'),
        );

        if (! $reset) {
            throw ValidationException::withMessages([
                'token' => 'Link de redefinição inválido ou expirado. Solicite um novo.',
            ]);
        }

        return response()->json(['data' => ['message' => 'Senha redefinida. Entre com a nova senha.']]);
    }
}
