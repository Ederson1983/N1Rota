<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\Actions\RegisterDriver;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

use function Illuminate\Support\defer;

final class RegisterController extends Controller
{
    public function __invoke(RegisterRequest $request, RegisterDriver $registerDriver): JsonResponse
    {
        $user = $registerDriver->handle(
            name: $request->validated('name'),
            email: $request->validated('email'),
            password: $request->validated('password'),
            profileType: $request->profileType(),
        );

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        // Depois da resposta: falha no envio não desfaz o cadastro (há reenvio).
        defer(fn () => rescue(fn () => $user->sendEmailVerificationNotification()));

        return UserResource::make($user)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
