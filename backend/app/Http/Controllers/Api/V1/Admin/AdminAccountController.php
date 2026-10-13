<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Models\AdminUser;
use App\Domain\Admin\Queries\AdminReadModel;
use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Http\Controllers\Controller;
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

        return response()->json(['data' => [...$this->accountPayload($account), 'history' => $history]]);
    }

    public function updateStatus(Request $request, string $user, AdminAudit $audit): JsonResponse
    {
        /** @var AdminUser $admin */
        $admin = $request->user('admin');

        if (! $admin->role->canManageAccounts()) {
            throw new AccessDeniedHttpException;
        }

        $data = $request->validate([
            'status' => ['required', Rule::in([UserStatus::Active->value, UserStatus::Suspended->value])],
            'reason' => ['required', 'string', 'min:5', 'max:200'],
        ], attributes: ['reason' => 'motivo']);

        $account = User::query()->find($user) ?? throw new NotFoundHttpException;

        if (! in_array($account->status, [UserStatus::Active, UserStatus::Suspended], true)) {
            throw new ConflictHttpException('Conta em processo de exclusão.');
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
                'status' => $row->subscription_status,
                'plan_code' => $row->plan_code,
                'current_period_end' => $row->current_period_end,
                'is_simulated' => $row->is_simulated === null ? null : (bool) $row->is_simulated,
            ],
        ];
    }
}
