<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Envia os avisos comerciais ao titular (dono) do tenant da assinatura,
 * depois do commit e sem derrubar o processamento se o e-mail falhar
 * (a falha fica no log). A mensagem sai do banco, não do navegador.
 */
final class SubscriptionMailer
{
    public function send(Subscription $subscription, string $kind, ?CarbonImmutable $date = null): void
    {
        $userId = DB::scalar(
            "select user_id from core.tenant_memberships where tenant_id = ? and role = 'owner' and status = 'active' limit 1",
            [$subscription->tenant_id],
        );
        $user = $userId === null ? null : User::query()->find($userId);

        if ($user === null) {
            return;
        }

        $notification = new SubscriptionUpdateNotification(
            $kind,
            (string) ($subscription->plan?->name ?? 'N1Rota'),
            $date,
            (bool) $subscription->is_simulated,
        );

        DB::afterCommit(fn () => rescue(fn () => $user->notify($notification)));
    }
}
