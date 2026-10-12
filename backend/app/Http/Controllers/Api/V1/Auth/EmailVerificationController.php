<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Domain\Identity\EmailVerificationLink;
use App\Domain\Identity\Models\User;
use App\Http\ApiProblem;
use App\Http\Controllers\Controller;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Confirmação de e-mail pelo link assinado. Não exige sessão: a assinatura
 * prova que o link foi emitido para este usuário e e-mail. Repetir um link
 * válido é inofensivo.
 */
final class EmailVerificationController extends Controller
{
    public function verify(Request $request, EmailVerificationLink $link, string $id): JsonResponse
    {
        $user = User::query()->find($id);

        if ($user === null || ! $link->isValidFor($request, $user)) {
            throw ApiProblem::invalidVerificationLink();
        }

        if ($user->markEmailAsVerified()) {
            event(new Verified($user));
        }

        return response()->json(['data' => ['email_verified' => true]]);
    }

    public function resend(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($user->hasVerifiedEmail()) {
            return response()->json(['data' => ['email_verified' => true]]);
        }

        $user->sendEmailVerificationNotification();

        return response()->json(['data' => ['email_verified' => false]], 202);
    }
}
