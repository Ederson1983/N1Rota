<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Admin\Federation\StaffFederation;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Queries\AdminReadModel;
use App\Domain\Identity\BrazilianPhone;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Contas dos motoristas vistas pela equipe Nissitech: identificação,
 * situação, assinatura e histórico comercial. Sem acesso a lançamentos
 * financeiros (o painel não consulta tabelas de tenant).
 */
final class AdminAccountController extends Controller
{
    private const SUBSCRIPTION_FILTERS = ['none', 'pending', 'active', 'past_due', 'suspended', 'canceled', 'expired'];

    public function index(Request $request, AdminReadModel $readModel): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', Rule::enum(UserStatus::class)],
            'subscription' => ['nullable', Rule::in(self::SUBSCRIPTION_FILTERS)],
            'origin' => ['nullable', Rule::in(['site', 'app'])],
            'plan' => ['nullable', 'string', 'max:40'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $page = $readModel->accounts($filters, (int) ($filters['page'] ?? 1));

        return response()->json([
            'data' => array_map(fn (object $row) => $this->accountPayload($row), $page->items()),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function show(Request $request, string $user, AdminReadModel $readModel, AdminAudit $audit): JsonResponse
    {
        $account = $readModel->account($user) ?? throw new NotFoundHttpException;
        $audit->record($request->user('admin'), 'admin.account_viewed', 'user', $user);

        $history = $account->tenant_id === null ? [] : array_map(fn (object $row) => [
            'kind' => $row->kind,
            'occurred_at' => $row->occurred_at,
            'from_status' => $row->from_status,
            'to_status' => $row->to_status,
            'source' => $row->source,
            'plan_code' => $row->plan_code,
            'amount' => $row->amount,
            'currency' => $row->currency,
            'payment_status' => $row->payment_status,
            'is_simulated' => (bool) $row->is_simulated,
        ], $readModel->subscriptionHistory($account->tenant_id));

        $privacy = array_map(fn (object $row) => [
            'id' => $row->id,
            'type' => $row->type,
            'status' => $row->status,
            'created_at' => $row->created_at,
            'confirmed_at' => $row->confirmed_at,
            'scheduled_for' => $row->scheduled_for,
            'completed_at' => $row->completed_at,
            'note' => $row->note,
        ], $readModel->privacyRequests($user));

        $contact = $readModel->contact($user);
        $phone = $contact?->phone;

        return response()->json(['data' => [
            ...$this->accountPayload($account),
            'phone' => $phone,
            'whatsapp_url' => BrazilianPhone::whatsappUrl($phone),
            'last_seen_at' => $contact?->last_seen_at === null ? null : CarbonImmutable::parse($contact->last_seen_at)->toIso8601ZuluString(),
            'history' => $history,
            'privacy_requests' => $privacy,
        ]]);
    }

    public function updateStatus(Request $request, string $user, AdminAudit $audit): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');

        if (! StaffFederation::can($request, $admin, AdminPermission::ManageAccounts)) {
            throw new AccessDeniedHttpException('Seu papel no painel não permite esta ação.');
        }

        $data = $request->validate([
            'status' => ['required', Rule::in([UserStatus::Active->value, UserStatus::Suspended->value])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
        ], attributes: ['reason' => 'motivo']);

        $account = User::query()->find($user) ?? throw new NotFoundHttpException;

        if (! in_array($account->status, [UserStatus::Active, UserStatus::Suspended], true)) {
            throw new ConflictHttpException($account->isPendingCommercialActivation()
                ? 'Esta conta exige pagamento confirmado e validação do e-mail para ativar.'
                : 'Conta em processo de exclusão.');
        }

        $from = $account->status;
        $account->status = UserStatus::from($data['status']);
        $account->save();

        if ($account->status === UserStatus::Suspended && config('session.driver') === 'database') {
            DB::table(config('session.table', 'sessions'))->where('user_id', $account->id)->delete();
        }

        $audit->record($admin, 'admin.account_status_changed', 'user', $account->id, [
            'from' => $from->value,
            'to' => $account->status->value,
            'reason' => $data['reason'],
        ]);

        return response()->json(['data' => ['status' => $account->status->value]]);
    }

    /** @return array<string, mixed> */
    private function accountPayload(object $row): array
    {
        return [
            'id' => $row->user_id,
            'name' => $row->name,
            'email' => $row->email,
            'status' => $row->user_status,
            'email_verified' => (bool) $row->email_verified,
            'created_at' => $row->created_at,
            'subscription' => [
                'id' => $row->subscription_id,
                'status' => $row->subscription_status,
                'plan_code' => $row->plan_code,
                'plan_name' => $row->plan_name,
                'price_amount' => $row->price_amount,
                'billing_interval' => $row->billing_interval,
                'current_period_end' => $row->current_period_end,
                'cancel_at' => $row->cancel_at,
                'is_simulated' => $row->is_simulated === null ? null : (bool) $row->is_simulated,
            ],
            // Origem da contratação: página de vendas (com a fonte da campanha) ou cadastro no app.
            'origin' => ['channel' => $row->origin, 'utm_source' => $row->utm_source],
            'open_privacy_requests' => (int) $row->open_privacy_requests,
            'deletion_requested' => (bool) $row->deletion_requested,
        ];
    }
}
