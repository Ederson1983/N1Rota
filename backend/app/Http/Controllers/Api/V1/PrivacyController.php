<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Identity\Models\User;
use App\Domain\Privacy\Actions\ConfirmAccountDeletion;
use App\Domain\Privacy\Actions\RequestAccountDeletion;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Privacy\PersonalDataExport;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Direitos do titular no N1Rota: exportação dos dados e exclusão da conta.
 * Ambos continuam disponíveis sem assinatura ativa.
 */
final class PrivacyController extends Controller
{
    public function export(Request $request, PersonalDataExport $export, TenantContext $context): StreamedResponse
    {
        /** @var User $user */
        $user = $request->user();
        $payload = json_encode($export->for($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $record = new PrivacyRequest([
            'user_id' => $user->id,
            'tenant_id' => $context->tenantId(),
            'type' => PrivacyRequest::TYPE_EXPORT,
            'status' => PrivacyRequest::COMPLETED,
            'ip_address' => $request->ip(),
        ]);
        $record->completed_at = now();
        $record->save();

        return response()->streamDownload(
            function () use ($payload): void {
                echo $payload;
            },
            'n1rota-meus-dados-'.now()->format('Y-m-d').'.json',
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'],
        );
    }

    public function requestDeletion(Request $request, RequestAccountDeletion $action, TenantContext $context): JsonResponse
    {
        $data = $request->validate(['password' => ['required', 'string', 'max:128']], attributes: ['password' => 'senha']);

        $action->handle($request->user(), $context->tenantId(), $data['password'], $request->ip());

        return response()->json(['data' => [
            'message' => 'Enviamos um link de confirmação para o seu e-mail. A conta só é excluída após a confirmação.',
        ]], 202);
    }

    public function confirmDeletion(Request $request, ConfirmAccountDeletion $action): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'size:64']], attributes: ['token' => 'link']);

        if (! $action->handle($data['token'])) {
            throw ValidationException::withMessages(['token' => 'Link de confirmação inválido ou expirado.']);
        }

        return response()->json(['data' => [
            'message' => 'Exclusão confirmada. O acesso à conta foi encerrado.',
        ]]);
    }
}
