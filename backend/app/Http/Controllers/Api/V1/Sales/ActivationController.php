<?php

namespace App\Http\Controllers\Api\V1\Sales;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\ActivationTokens;
use App\Domain\Sales\CommercialActivation;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\Enums\IntentStatus;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Models\CheckoutIntent;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceIdleTimeout;
use App\Http\Resources\UserResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rules\Password;
use Symfony\Component\HttpFoundation\Response;

/**
 * Primeiro acesso de uma conta criada após o pagamento: o link do e-mail
 * prova a posse do endereço, o motorista cria a senha e entra. O e-mail
 * fica confirmado pelo próprio uso do link.
 */
final class ActivationController extends Controller
{
    private const MAX_PASSWORD_LENGTH = 128;

    /** Confere o link sem consumi-lo (tela de criação de senha). */
    public function inspect(Request $request, ActivationTokens $tokens): JsonResponse
    {
        $result = $tokens->inspect((string) $request->input('token'));
        $this->assertUsable($result);
        $this->assertPaid($result);
        $user = User::query()->findOrFail($result['user_id']);

        return response()->json(['data' => ['name' => $user->name, 'email' => $user->email]]);
    }

    public function activate(Request $request, ActivationTokens $tokens, FunnelRecorder $funnel): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', 'max:'.self::MAX_PASSWORD_LENGTH, Password::defaults()],
        ], attributes: ['password' => 'senha']);

        $user = DB::transaction(function () use ($validated, $tokens, $funnel): User {
            $result = $tokens->inspect($validated['token']);
            $this->assertUsable($result);
            $this->assertPaid($result);
            $result = $tokens->inspect($validated['token'], lock: true);
            $this->assertUsable($result);

            $user = User::query()->lockForUpdate()->findOrFail($result['user_id']);
            $user->password = $validated['password'];
            $user->email_verified_at ??= now();
            if ($user->isPendingCommercialActivation()) {
                $user->status = UserStatus::Active;
            } elseif (! $user->isActive()) {
                throw new ApiProblem(409, 'activation_unavailable', 'Esta conta não pode ser ativada. Fale com a Nissitech.');
            }
            $user->save();
            $tokens->consume($result['id']);

            $intent = CheckoutIntent::query()->lockForUpdate()->find($result['intent_id']);
            if ($intent?->status === IntentStatus::Paid) {
                $intent->status = IntentStatus::Activated;
                $intent->activated_at = now();
                $intent->save();
                $funnel->record(FunnelEvent::AccountActivated, $intent, isSimulated: $intent->is_simulated);
            }

            return $user;
        });

        // Outra conta aberta neste navegador é encerrada antes de entrar na nova.
        Auth::guard('web')->logout();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        EnforceIdleTimeout::touch($request);

        return UserResource::make($user->fresh())->response()->setStatusCode(Response::HTTP_OK);
    }

    /** @param  array<string, mixed>  $result */
    private function assertUsable(array $result): void
    {
        if ($result['status'] === 'expired') {
            throw new ApiProblem(410, 'activation_expired', 'Este link de ativação expirou. Peça um novo link abaixo.');
        }

        if ($result['status'] !== 'valid') {
            throw new ApiProblem(422, 'invalid_activation_link', 'Link de ativação inválido ou já utilizado. Se você já criou sua senha, entre normalmente.');
        }
    }

    private function assertPaid(array $result): void
    {
        $intent = CheckoutIntent::query()->lockForUpdate()->find($result['intent_id']);
        if ($intent === null || ! app(CommercialActivation::class)->canActivate($intent)) {
            throw new ApiProblem(409, 'payment_required', 'A ativação exige o primeiro pagamento confirmado e não estornado.');
        }
    }
}
