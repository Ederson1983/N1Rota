<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Billing\Actions\RequestCancellation;
use App\Domain\Billing\Actions\RevokeCancellation;
use App\Domain\Billing\Enums\EventSource;
use App\Domain\Billing\Enums\ProviderEventType;
use App\Domain\Billing\Models\Subscription;
use App\Domain\Billing\Simulation\SimulatedProviderEvents;
use App\Domain\Tenancy\Database\TenantTransaction;
use App\Domain\Tenancy\Scopes\TenantScope;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Assinaturas no painel. Leituras pelas funções do schema admin; toda
 * alteração passa pela máquina de estados do billing, sob o RLS do tenant
 * da assinatura, e é auditada. Eventos simulados só existem para
 * assinaturas do provedor simulado em desenvolvimento e testes.
 */
final class AdminSubscriptionController extends Controller
{
    use AdminRequests;

    private const PER_PAGE = 20;

    private const STATUSES = ['pending', 'active', 'past_due', 'suspended', 'canceled', 'expired'];

    /** Cenários do provedor simulado disponíveis no painel. */
    private const SIMULATIONS = ['payment_succeeded', 'payment_pending', 'payment_failed', 'payment_refunded', 'subscription_suspended', 'duplicate_webhook'];

    public function __construct(
        private readonly TenantTransaction $tenantTransaction,
        private readonly AdminAudit $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(self::STATUSES)],
            'plano' => ['nullable', 'string', 'max:40'],
            'simulados' => ['nullable', 'boolean'],
            'busca' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);
        $page = (int) ($filters['page'] ?? 1);
        $search = filled($filters['busca'] ?? null) ? '%'.addcslashes((string) $filters['busca'], '\\%_').'%' : null;

        $rows = DB::select('select * from admin.list_subscriptions(?, ?, ?, ?, ?, ?)', [
            $filters['status'] ?? null,
            $filters['plano'] ?? null,
            array_key_exists('simulados', $filters) && $filters['simulados'] !== null ? (bool) $filters['simulados'] : null,
            $search,
            self::PER_PAGE,
            ($page - 1) * self::PER_PAGE,
        ]);
        $total = (int) ($rows[0]->total_count ?? 0);

        return response()->json([
            'data' => array_map(fn (object $row): array => $this->payload($row), $rows),
            'meta' => [
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / self::PER_PAGE)),
                'per_page' => self::PER_PAGE,
                'total' => $total,
            ],
        ]);
    }

    public function show(Request $request, string $subscription): JsonResponse
    {
        $row = $this->row($subscription);
        $this->audit->record($this->admin($request), 'admin.subscription_viewed', 'subscription', $subscription);

        $events = DB::select(
            'select id, from_status, to_status, source, reason, monthly_amount, occurred_at from admin.billing_subscription_events()
              where subscription_id = ? order by occurred_at desc, id desc limit 100',
            [$subscription],
        );
        $transactions = DB::select(
            'select id, provider_reference, amount, currency, status, failure_reason, is_simulated, occurred_at
               from admin.billing_transactions() where subscription_id = ? order by occurred_at desc limit 100',
            [$subscription],
        );
        $webhooks = DB::select(
            'select event_type, processing_status, processing_note, received_at, processed_at
               from admin.billing_webhook_events() where subscription_id = ? order by received_at desc limit 50',
            [$subscription],
        );

        return response()->json(['data' => [
            ...$this->payload($row),
            'history' => array_map(fn (object $event): array => [
                'from_status' => $event->from_status,
                'to_status' => $event->to_status,
                'source' => $event->source,
                'reason' => $event->reason,
                'monthly_amount' => $event->monthly_amount,
                'occurred_at' => self::iso($event->occurred_at),
            ], $events),
            'transactions' => array_map(fn (object $transaction): array => [
                'id' => $transaction->id,
                'provider_reference' => $transaction->provider_reference,
                'amount' => $transaction->amount,
                'currency' => $transaction->currency,
                'status' => $transaction->status,
                'failure_reason' => $transaction->failure_reason,
                'is_simulated' => (bool) $transaction->is_simulated,
                'occurred_at' => self::iso($transaction->occurred_at),
            ], $transactions),
            'webhooks' => array_map(fn (object $webhook): array => [
                'event_type' => $webhook->event_type,
                'status' => $webhook->processing_status,
                'note' => $webhook->processing_note,
                'received_at' => self::iso($webhook->received_at),
                'processed_at' => self::iso($webhook->processed_at),
            ], $webhooks),
            'simulations' => $row->is_simulated && app(SimulatedProviderEvents::class)->available() ? self::SIMULATIONS : [],
        ]]);
    }

    public function cancel(Request $request, string $subscription, RequestCancellation $cancel): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageSubscriptions);
        $data = $request->validate([
            'mode' => ['required', Rule::in(['period_end', 'immediate'])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
        ], attributes: ['reason' => 'motivo', 'mode' => 'forma de cancelamento']);

        $row = $this->row($subscription);
        $outcome = $this->tenantTransaction->run($row->tenant_id, fn () => $cancel->handle(
            $this->model($row->tenant_id, $subscription),
            EventSource::Admin,
            immediate: $data['mode'] === 'immediate',
        ));

        $this->audit->record($admin, 'admin.subscription_cancel_requested', 'subscription', $subscription, [
            'mode' => $data['mode'],
            'outcome' => $outcome,
            'reason' => $data['reason'],
        ]);

        return response()->json(['data' => [...$this->payload($this->row($subscription)), 'outcome' => $outcome]]);
    }

    public function revokeCancellation(Request $request, string $subscription, RevokeCancellation $revoke): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageSubscriptions);
        $data = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:200']], attributes: ['reason' => 'motivo']);

        $row = $this->row($subscription);
        $this->tenantTransaction->run($row->tenant_id, fn () => $revoke->handle($this->model($row->tenant_id, $subscription), EventSource::Admin));
        $this->audit->record($admin, 'admin.subscription_cancel_revoked', 'subscription', $subscription, ['reason' => $data['reason']]);

        return response()->json(['data' => $this->payload($this->row($subscription))]);
    }

    /** Cenário do provedor SIMULADO (sem dinheiro real), pelo caminho normal dos webhooks. */
    public function simulate(Request $request, string $subscription, SimulatedProviderEvents $simulated): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageSubscriptions);
        $data = $request->validate([
            'event' => ['required', Rule::in(self::SIMULATIONS)],
            'transaction_id' => ['nullable', 'uuid'],
        ]);

        $row = $this->row($subscription);
        if (! $row->is_simulated || ! $simulated->available()) {
            throw new ConflictHttpException('Cenários simulados só se aplicam a assinaturas do provedor simulado em desenvolvimento.');
        }

        $model = $this->tenantTransaction->run($row->tenant_id, fn () => $this->model($row->tenant_id, $subscription));
        $options = [];

        if ($data['event'] === 'payment_refunded') {
            $reference = DB::scalar(
                "select provider_reference from admin.billing_transactions()
                  where subscription_id = ? and status = 'succeeded' and (?::uuid is null or id = ?::uuid)
                  order by occurred_at desc limit 1",
                [$subscription, $data['transaction_id'] ?? null, $data['transaction_id'] ?? null],
            ) ?? throw new ConflictHttpException('Nenhum pagamento aprovado para estornar.');
            $options['payment_reference'] = $reference;
        }

        if ($data['event'] === 'duplicate_webhook') {
            // Mesmo evento entregue duas vezes: a segunda entrega precisa ser descartada.
            $options['event_id'] = 'sim_evt_dup_'.Str::lower((string) Str::ulid());
            $outcomes = [
                $simulated->emit($model, ProviderEventType::PaymentSucceeded, $options),
                $simulated->emit($model, ProviderEventType::PaymentSucceeded, $options),
            ];
        } else {
            $outcomes = [$simulated->emit($model, ProviderEventType::from($data['event']), $options)];
        }

        $this->audit->record($admin, 'admin.subscription_simulated_event', 'subscription', $subscription, [
            'event' => $data['event'],
            'outcomes' => implode(',', $outcomes),
            'simulated' => true,
        ]);

        return response()->json(['data' => [...$this->payload($this->row($subscription)), 'outcomes' => $outcomes]]);
    }

    /**
     * Reconciliação: aplica o que já deveria ter acontecido (cancelamento
     * agendado vencido) e resume a caixa de eventos da assinatura. Com
     * provedor real, a consulta ao provedor depende da integração.
     */
    public function reconcile(Request $request, string $subscription, SimulatedProviderEvents $simulated): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageSubscriptions);
        $row = $this->row($subscription);
        $actions = [];

        if (! $row->is_simulated) {
            throw new ConflictHttpException('A reconciliação com o provedor real depende da integração do pagamento online.');
        }

        if ($row->cancel_at !== null && CarbonImmutable::parse($row->cancel_at)->isPast() && ! in_array($row->status, ['canceled', 'expired'], true) && $simulated->available()) {
            $model = $this->tenantTransaction->run($row->tenant_id, fn () => $this->model($row->tenant_id, $subscription));
            $actions[] = 'cancel_applied:'.$simulated->emit($model, ProviderEventType::SubscriptionCanceled, ['event_id' => 'sim_evt_cancel_'.$subscription]);
        }

        $inbox = DB::select(
            'select processing_status, count(*) as total from admin.billing_webhook_events() where subscription_id = ? group by processing_status',
            [$subscription],
        );

        $this->audit->record($admin, 'admin.subscription_reconciled', 'subscription', $subscription, ['actions' => implode(',', $actions) ?: 'none']);

        return response()->json(['data' => [
            ...$this->payload($this->row($subscription)),
            'reconciliation' => [
                'actions' => $actions,
                'inbox' => array_map(fn (object $item): array => ['status' => $item->processing_status, 'total' => (int) $item->total], $inbox),
            ],
        ]]);
    }

    private function row(string $subscription): object
    {
        if (! Str::isUuid($subscription)) {
            throw new NotFoundHttpException;
        }

        return DB::selectOne('select * from admin.list_subscriptions(null, null, null, null, 1, 0, ?)', [$subscription])
            ?? throw new NotFoundHttpException;
    }

    private function model(string $tenantId, string $subscription): Subscription
    {
        return Subscription::withoutGlobalScope(TenantScope::class)
            ->with('plan')
            ->where('tenant_id', $tenantId)
            ->whereKey($subscription)
            ->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(object $row): array
    {
        return [
            'id' => $row->id,
            'customer' => ['id' => $row->user_id, 'name' => $row->customer_name, 'email' => $row->customer_email],
            'plan' => ['code' => $row->plan_code, 'name' => $row->plan_name],
            'status' => $row->status,
            'provider' => $row->provider,
            'is_simulated' => (bool) $row->is_simulated,
            'provider_subscription_ref' => $row->provider_subscription_ref,
            'price_amount' => $row->price_amount,
            'currency' => $row->currency,
            'billing_interval' => $row->billing_interval,
            'current_period_start' => self::iso($row->current_period_start),
            'current_period_end' => self::iso($row->current_period_end),
            'cancel_requested_at' => self::iso($row->cancel_requested_at),
            'cancel_at' => self::iso($row->cancel_at),
            'cancel_source' => $row->cancel_source,
            'canceled_at' => self::iso($row->canceled_at),
            'created_at' => self::iso($row->created_at),
            'last_payment' => $row->last_payment_status === null ? null : ['status' => $row->last_payment_status, 'occurred_at' => self::iso($row->last_payment_at)],
            'pending_payments' => (int) $row->pending_payments,
        ];
    }

    private static function iso(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value)->toIso8601String();
    }
}
