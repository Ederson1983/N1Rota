<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Sales\Attribution;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\FunnelRecorder;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

final class RegisterController extends Controller
{
    public function __invoke(RegisterRequest $request, RegisterDriver $registerDriver, FunnelRecorder $funnel): JsonResponse
    {
        $user = $registerDriver->handle(
            name: $request->validated('name'),
            email: $request->validated('email'),
            password: $request->validated('password'),
            profileType: $request->profileType(),
            phone: $request->phone(),
        );

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        EnforceIdleTimeout::touch($request);

        // O e-mail vai para a fila (worker, com novas tentativas); uma falha ao
        // enfileirar é registrada e não desfaz o cadastro (há reenvio).
        rescue(fn () => $user->sendEmailVerificationNotification());

        // Contagem de cadastros por campanha: só utm_source/medium/campaign,
        // sem vínculo com o usuário e sem identificadores de clique. Uma falha
        // aqui nunca impede o cadastro.
        rescue(fn () => $funnel->record(
            FunnelEvent::SignUp,
            path: '/cadastro',
            utm: Attribution::sanitize($request->campaign(), advertisingConsent: false),
        ));

        return UserResource::make($user)
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }
}
