<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Billing\SubscriptionAccess;
use App\Domain\Identity\Models\User;
use App\Domain\Privacy\Actions\ConfirmAccountDeletion;
use App\Domain\Privacy\Actions\RequestAccountDeletion;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Privacy\PersonalDataDocument;
use App\Domain\Privacy\PersonalDataExport;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\Pdf\PdfRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Direitos do titular no N1Rota: cópia legível dos dados (PDF), exportação
 * estruturada (portabilidade, sob pedido ao suporte) e exclusão da conta.
 * Todos continuam disponíveis sem assinatura ativa.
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

    /** Situação dos pedidos do titular (exclusão aguardando confirmação, última cópia) e efeito na assinatura. */
    public function state(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $deletion = PrivacyRequest::query()
            ->where('user_id', $user->id)
            ->where('type', PrivacyRequest::TYPE_DELETION)
            ->where('status', PrivacyRequest::PENDING)
            ->where('expires_at', '>', now())
            ->latest()
            ->first();
        $lastCopy = PrivacyRequest::query()
            ->where('user_id', $user->id)
            ->whereIn('type', [PrivacyRequest::TYPE_ACCESS, PrivacyRequest::TYPE_EXPORT])
            ->latest()
            ->first()?->created_at;
        $subscription = SubscriptionAccess::currentSubscription();

        return response()->json(['data' => [
            'deletion' => $deletion === null ? null : [
                'status' => 'pending_confirmation',
                'requested_at' => $deletion->created_at?->toIso8601String(),
                'expires_at' => $deletion->expires_at?->toIso8601String(),
            ],
            'last_copy_at' => $lastCopy?->toIso8601String(),
            'open_subscription' => $subscription !== null && $subscription->status->isOpen(),
        ]]);
    }

    /** Cópia legível de todos os dados do titular, lida sob o RLS do próprio tenant. */
    public function dataCopy(Request $request, PersonalDataExport $export, PersonalDataDocument $document, PdfRenderer $pdf, TenantContext $context): Response
    {
        /** @var User $user */
        $user = $request->user();
        $tenant = $context->tenant();
        $data = $document->build($export->for($user), now()->toImmutable(), $tenant->timezone);

        $record = new PrivacyRequest([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'type' => PrivacyRequest::TYPE_ACCESS,
            'status' => PrivacyRequest::COMPLETED,
            'ip_address' => $request->ip(),
        ]);
        $record->completed_at = now();
        $record->save();

        return $pdf->download('pdf.personal-data', $data, 'n1rota-copia-dos-meus-dados-'.now($tenant->timezone)->format('Y-m-d').'.pdf', 'landscape');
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
