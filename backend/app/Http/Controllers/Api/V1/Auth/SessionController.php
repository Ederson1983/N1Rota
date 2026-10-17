<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response as HttpStatus;

/**
 * Login e logout por sessão (Sanctum SPA, cookie HttpOnly).
 */
final class SessionController extends Controller
{
    public function store(LoginRequest $request): JsonResponse
    {
        $authenticated = Auth::guard('web')->attemptWhen(
            $request->credentials(),
            fn (User $user): bool => $user->isActive(),
        );

        if (! $authenticated) {
            // Mensagem única para e-mail inexistente, senha errada ou conta
            // suspensa: evita enumeração de usuários.
            throw ValidationException::withMessages([
                'email' => 'E-mail ou senha incorretos.',
            ]);
        }

        $request->session()->regenerate();
        EnforceIdleTimeout::touch($request);

        return UserResource::make($request->user())
            ->response()
            ->setStatusCode(HttpStatus::HTTP_OK);
    }

    public function destroy(Request $request): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
