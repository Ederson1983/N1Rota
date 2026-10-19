<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Plan;
use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Identity\Models\User;
use App\Domain\Sales\Actions\IdentifyBuyer;
use App\Domain\Sales\Attribution;
use App\Domain\Sales\Enums\FunnelEvent;
use App\Domain\Sales\FunnelRecorder;
use App\Domain\Sales\Notifications\ResumeCheckoutNotification;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class RegisterController extends Controller
{
    public function __invoke(RegisterRequest $request, RegisterDriver $registerDriver, FunnelRecorder $funnel, IdentifyBuyer $identify, GatewayRegistry $gateways): JsonResponse
    {
        $gateways->current() ?? throw ApiProblem::billingUnavailable();
        $code = config('n1rota.sales.default_plan');
        $plan = Plan::query()->offered()->when(is_string($code) && $code !== '', fn ($query) => $query->where('code', $code))->first()
            ?? throw ApiProblem::billingUnavailable();
        $intent = DB::transaction(function () use ($request, $registerDriver, $identify, $plan) {
            DB::statement('select pg_advisory_xact_lock(hashtext(?))', ['commercial-registration:'.$request->validated('email')]);
            $existing = User::query()->where('email', $request->validated('email'))->first();
            if ($existing !== null) {
                return null;
            }
            $user = $registerDriver->handle(
                name: $request->validated('name'),
                email: $request->validated('email'),
                password: $request->validated('password'),
                profileType: $request->profileType(),
                phone: $request->phone(),
                commercial: true,
            );
            [$intent] = $identify->handle($plan, $user, null, null, $request->campaign(), (array) $request->input('consent', []));
            DB::afterCommit(fn () => rescue(fn () => $user->notify(new ResumeCheckoutNotification($intent->public_id))));

            return $intent;
        });
        if ($intent === null) {
            return response()->json(['data' => ['pending_activation' => true, 'checkout_id' => null, 'message' => 'Se você já iniciou um cadastro, recupere o link de contratação pelo e-mail.']], 202);
        }

        // Contagem de cadastros por campanha: só utm_source/medium/campaign,
        // sem vínculo com o usuário e sem identificadores de clique. Uma falha
        // aqui nunca impede o cadastro.
        rescue(fn () => $funnel->record(
            FunnelEvent::SignUp,
            path: '/cadastro',
            utm: Attribution::sanitize($request->campaign(), advertisingConsent: false),
        ));

        return response()->json(['data' => ['pending_activation' => true, 'checkout_id' => $intent->public_id]], 201);
    }
}
