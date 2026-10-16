<?php

namespace App\Domain\Billing\Actions;

use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Gateway\GatewayRegistry;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Notifications\SubscriptionUpdateNotification;
use App\Domain\Billing\SubscriptionMailer;
use App\Http\ApiProblem;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/** Desfaz um cancelamento agendado antes da data de encerramento. */
final class RevokeCancellation
{
    public function __construct(
        private readonly GatewayRegistry $gateways,
        private readonly SubscriptionMailer $mailer,
    ) {}

    public function handle(Subscription $subscription, EventSource $source): void
    {
        if (! $subscription->hasScheduledCancellation() || ($subscription->cancel_at !== null && $subscription->cancel_at->isPast())) {
            throw new ConflictHttpException('Não há cancelamento agendado que possa ser desfeito.');
        }

        $gateway = $this->gateways->forProvider($subscription->provider)
            ?? throw ApiProblem::providerUnavailable();

        DB::transaction(function () use ($subscription, $source, $gateway): void {
            $gateway->revokeCancellation($subscription);

            $subscription->cancel_requested_at = null;
            $subscription->cancel_at = null;
            $subscription->cancel_source = null;
            $subscription->save();
            $subscription->recordMilestone($source, 'cancel_revoked');
            $this->mailer->send($subscription, SubscriptionUpdateNotification::CANCELLATION_REVOKED, $subscription->current_period_end);
        });
    }
}
