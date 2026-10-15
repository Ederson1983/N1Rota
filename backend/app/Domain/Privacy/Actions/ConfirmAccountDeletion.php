<?php

namespace App\Domain\Privacy\Actions;

use App\Domain\Billing\Actions\RequestCancellation;
use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Segunda etapa: o link do e-mail confirma a exclusão. A conta deixa de dar
 * acesso imediatamente (sessões encerradas); o apagamento dos dados segue a
 * política de retenção configurada (ProcessAccountDeletion).
 *
 * Assinatura em aberto é cancelada imediatamente no provedor (sem novas
 * cobranças). Se o provedor não estiver disponível, a exclusão segue e o
 * pedido fica anotado para a equipe concluir o cancelamento.
 */
final class ConfirmAccountDeletion
{
    public function __construct(
        private readonly TenantTransaction $tenantTransaction,
        private readonly RequestCancellation $cancel,
    ) {}

    /** @return bool falso para token inválido, expirado ou já usado */
    public function handle(#[\SensitiveParameter] string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $request = PrivacyRequest::query()
                ->where('token_hash', PrivacyRequest::hashToken($token))
                ->where('type', PrivacyRequest::TYPE_DELETION)
                ->where('status', PrivacyRequest::PENDING)
                ->lockForUpdate()
                ->first();

            if ($request === null || $request->expires_at?->isPast()) {
                return false;
            }

            $days = config('n1rota.privacy.erase_after_days');
            $subscriptionNote = $this->cancelSubscription($request->tenant_id);

            $request->forceFill([
                'status' => PrivacyRequest::CONFIRMED,
                'confirmed_at' => now(),
                'token_hash' => null,
                'scheduled_for' => $days === null ? null : now()->addDays($days),
                'note' => trim(($days === null ? 'Aguardando definição do prazo de retenção. ' : '').($subscriptionNote ?? '')) ?: null,
            ])->save();

            $user = $request->user;
            $user->status = UserStatus::DeletionRequested;
            $user->save();

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            return true;
        });
    }

    /** @return string|null observação para a equipe quando o cancelamento não pôde ser feito */
    private function cancelSubscription(?string $tenantId): ?string
    {
        if ($tenantId === null) {
            return null;
        }

        return $this->tenantTransaction->run($tenantId, function () use ($tenantId): ?string {
            $subscription = Subscription::withoutGlobalScope(TenantScope::class)
                ->with('plan')
                ->where('tenant_id', $tenantId)
                ->whereNotIn('status', ['canceled', 'expired'])
                ->first();

            if ($subscription === null) {
                return null;
            }

            try {
                $this->cancel->handle($subscription, EventSource::User, immediate: true, reason: 'account_deletion');

                return null;
            } catch (ApiProblem|HttpException) {
                return 'Assinatura não cancelada no provedor (indisponível): concluir pelo painel.';
            }
        });
    }
}
