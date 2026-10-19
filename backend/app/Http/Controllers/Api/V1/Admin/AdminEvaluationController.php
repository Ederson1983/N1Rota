<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Domain\Evaluation\Models\EvaluationGrant;
use App\Domain\Evaluation\Notifications\EvaluationGrantedNotification;
use App\Domain\Identity\Models\User;
use App\Http\ApiProblem;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Programa de Avaliação no painel: vagas, localização de contas pelo e-mail
 * cadastrado, avaliações de 15/30 dias e licenças gratuitas de cortesia,
 * concessão, alteração de prazo, revogação, histórico e avaliações recebidas.
 * As regras (e-mail confirmado, assinatura paga, duplicidade,
 * vagas, concorrência) ficam nas funções admin.* do banco; toda alteração é
 * auditada. O painel só lê as avaliações, nunca as altera.
 */
final class AdminEvaluationController extends Controller
{
    use AdminRequests;

    /** Recusas das funções do banco → status HTTP. */
    private const REFUSALS = [
        'invalid_days' => 422,
        'invalid_term' => 422,
        'reason_required' => 422,
        'email_not_verified' => 422,
        'account_inactive' => 422,
        'not_found' => 404,
        'forbidden' => 403,
        'already_active' => 409,
        'has_subscription' => 409,
        'no_slots' => 409,
        'not_active' => 409,
        'already_scheduled' => 409,
        'notice_required' => 422,
        'invalid_exception' => 422,
    ];

    public function __construct(private readonly AdminAudit $audit) {}

    public function index(): JsonResponse
    {
        $max = (int) config('n1rota.evaluation.max_active');
        $now = now()->toImmutable();
        $active = (int) DB::scalar('select admin.evaluation_active_count(?)', [$now]);

        return response()->json(['data' => [
            'slots' => ['max' => $max, 'active' => $active, 'available' => max(0, $max - $active)],
            'access_enforced' => (bool) config('n1rota.billing.enforce'),
            'revocations' => DB::select('select r.*, a.name as requested_by_name from admin.courtesy_revocations() r join core.admin_users a on a.id = r.requested_by'),
            'grants' => array_map(fn (object $row): array => [
                'id' => $row->id,
                'user_id' => $row->user_id,
                'user_name' => $row->user_name,
                'user_email' => $row->user_email,
                'days' => $row->days === null ? null : (int) $row->days,
                'kind' => $row->kind,
                'months' => $row->months === null ? null : (int) $row->months,
                'grant_reason' => $row->grant_reason,
                'status' => $row->status,
                'starts_at' => $row->starts_at,
                'ends_at' => $row->ends_at,
                'granted_by' => $row->granted_by_name,
                'revoked_at' => $row->revoked_at,
                'revoked_by' => $row->revoked_by_name,
                'revoke_reason' => $row->revoke_reason,
                'created_at' => $row->created_at,
                'feedback_versions' => (int) $row->feedback_versions,
            ], DB::select('select * from admin.license_grants(100, 0, ?)', [$now])),
            'feedback' => array_map(fn (object $row): array => [
                'id' => $row->id,
                'grant_id' => $row->grant_id,
                'user_name' => $row->user_name,
                'user_email' => $row->user_email,
                'version' => (int) $row->version,
                'overall' => (int) $row->overall,
                'ease' => (int) $row->ease,
                'features' => $row->features,
                'difficulties' => $row->difficulties,
                'suggestions' => $row->suggestions,
                'comment' => $row->comment,
                'created_at' => $row->created_at,
            ], DB::select('select * from admin.evaluation_feedback(200, 0)')),
        ]]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:254']], [], ['email' => 'e-mail']);
        $row = DB::selectOne('select * from admin.license_find_account(?, ?)', [$data['email'], now()->toImmutable()]);

        if ($row === null) {
            throw new ApiProblem(404, 'not_found', 'Nenhuma conta do N1Rota usa este e-mail.');
        }

        return response()->json(['data' => [
            'user_id' => $row->user_id,
            'name' => $row->name,
            'email' => $row->email,
            'user_status' => $row->user_status,
            'email_verified' => (bool) $row->email_verified,
            'created_at' => $row->created_at,
            'subscription_status' => $row->subscription_status ?? 'none',
            'has_paid_access' => (bool) $row->has_paid_access,
            'has_open_subscription' => (bool) $row->has_open_subscription,
            'current_grant' => $row->current_grant_id === null ? null : [
                'id' => $row->current_grant_id,
                'kind' => $row->current_grant_kind,
                'status' => $row->current_grant_status,
                'ends_at' => $row->current_grant_ends_at,
            ],
            'grants_count' => (int) $row->grants_count,
        ]]);
    }

    public function grant(Request $request): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageEvaluations);
        $courtesy = $request->input('kind') === EvaluationGrant::KIND_COURTESY;
        $data = $request->validate([
            'user_id' => ['required', 'uuid'],
            'kind' => ['sometimes', 'required', Rule::in([EvaluationGrant::KIND_EVALUATION, EvaluationGrant::KIND_COURTESY])],
            'days' => [Rule::excludeIf($courtesy), 'required', 'integer', 'in:15,30'],
            'months' => [Rule::excludeIf(! $courtesy), 'present', 'nullable', 'integer', 'in:6,12'],
            'reason' => [Rule::excludeIf(! $courtesy), 'required', 'string', 'min:3', 'max:300'],
        ], [], ['user_id' => 'conta', 'days' => 'duração', 'months' => 'prazo', 'reason' => 'motivo']);

        $now = now()->toImmutable();
        // Concessão e auditoria juntas: ou as duas são gravadas, ou nenhuma.
        $grantId = $this->refusable(fn () => DB::transaction(function () use ($data, $admin, $now, $courtesy): string {
            if ($courtesy) {
                $id = (string) DB::scalar('select admin.grant_courtesy(?, ?, ?, ?, ?)', [
                    $data['user_id'], $data['months'], $admin->id, $data['reason'], $now,
                ]);
                $this->audit->record($admin, 'admin.courtesy_granted', 'user', $data['user_id'], [
                    'grant_id' => $id, 'months' => $data['months'], 'reason' => $data['reason'],
                ]);

                return $id;
            }

            $id = (string) DB::scalar('select admin.grant_evaluation(?, ?, ?, ?, ?)', [
                $data['user_id'], (int) $data['days'], $admin->id, (int) config('n1rota.evaluation.max_active'), $now,
            ]);
            $this->audit->record($admin, 'admin.evaluation_granted', 'user', $data['user_id'], ['grant_id' => $id, 'days' => (int) $data['days']]);

            return $id;
        }));

        // Aviso ao participante pela fila (entregue quando o SMTP estiver disponível).
        if (! $courtesy) {
            $user = User::query()->find($data['user_id']);
            $user?->notify(new EvaluationGrantedNotification((int) $data['days'], $now->addDays((int) $data['days'])));
        }

        return response()->json(['data' => ['id' => $grantId]], 201);
    }

    public function update(Request $request, string $grant): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageEvaluations);
        $data = $request->validate([
            'mode' => ['required', Rule::in(['renew', 'change'])],
            'months' => ['present', 'nullable', 'integer', 'in:6,12'],
            'reason' => ['required', 'string', 'min:3', 'max:300'],
        ], [], ['mode' => 'operação', 'months' => 'prazo', 'reason' => 'motivo']);

        $row = $this->refusable(fn () => DB::transaction(function () use ($grant, $admin, $data): object {
            $row = DB::selectOne('select * from admin.change_courtesy(?, ?, ?, ?, ?)', [
                $grant, $data['mode'], $data['months'], $admin->id, now()->toImmutable(),
            ]);
            $this->audit->record($admin, $data['mode'] === 'renew' ? 'admin.courtesy_renewed' : 'admin.courtesy_changed', 'user', $row->user_id, [
                'grant_id' => $grant, 'months' => $data['months'], 'reason' => $data['reason'],
                'previous_ends_at' => $row->previous_ends_at, 'ends_at' => $row->ends_at,
            ]);

            return $row;
        }));

        return response()->json(['data' => ['id' => $grant, 'ends_at' => $row->ends_at]]);
    }

    public function revoke(Request $request, string $grant): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageEvaluations);
        $immediate = $request->input('mode') === 'immediate';
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:300'],
            'mode' => ['sometimes', 'required', Rule::in(['notice', 'immediate'])],
            'exception' => [Rule::requiredIf($immediate), Rule::prohibitedIf(! $immediate), Rule::in(['fraud', 'abuse', 'security'])],
        ], [], ['reason' => 'justificativa', 'exception' => 'hipótese de revogação imediata']);

        $result = $this->refusable(fn () => DB::transaction(function () use ($grant, $admin, $data, $immediate): array {
            $row = DB::selectOne('select kind from admin.license_grant(?)', [$grant]);
            if ($row?->kind === EvaluationGrant::KIND_COURTESY) {
                $id = DB::scalar('select admin.request_courtesy_revocation(?, ?, ?, ?, ?)', [
                    $grant, $admin->id, $data['reason'], $immediate ? $data['exception'] : null, now()->toImmutable(),
                ]);
                $user = DB::selectOne('select user_id from admin.license_grant(?)', [$grant]);
                $this->audit->record($admin, $immediate ? 'admin.courtesy_revoked' : 'admin.courtesy_revocation_requested', 'user', $user->user_id, [
                    'grant_id' => $grant, 'revocation_id' => $id, 'reason' => $data['reason'], 'exception' => $data['exception'] ?? null,
                ]);

                return ['id' => $grant, 'revocation_id' => $id, 'status' => $immediate ? 'revoked' : 'pending_notice'];
            }
            $userId = (string) DB::scalar('select admin.revoke_evaluation(?, ?, ?, ?)', [$grant, $admin->id, $data['reason'], now()->toImmutable()]);
            $this->audit->record($admin, 'admin.evaluation_revoked', 'user', $userId, ['grant_id' => $grant, 'reason' => $data['reason']]);

            return ['id' => $grant, 'status' => 'revoked'];
        }));

        return response()->json(['data' => $result]);
    }

    public function cancelRevocation(Request $request, string $revocation): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::ManageEvaluations);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:300']]);
        $this->refusable(fn () => DB::transaction(function () use ($revocation, $admin, $data): void {
            $grant = DB::scalar('select admin.cancel_courtesy_revocation(?, ?, ?, ?)', [$revocation, $admin->id, $data['reason'], now()->toImmutable()]);
            $user = DB::selectOne('select user_id from admin.license_grant(?)', [$grant]);
            $this->audit->record($admin, 'admin.courtesy_revocation_canceled', 'user', $user->user_id, [
                'grant_id' => $grant, 'revocation_id' => $revocation, 'reason' => $data['reason'],
            ]);
        }));

        return response()->json(['data' => ['id' => $revocation, 'status' => 'canceled']]);
    }

    /**
     * Executa uma função do banco; as recusas das regras (SQLSTATE P0001,
     * mensagem "código: texto") viram respostas claras, o resto é erro interno.
     */
    private function refusable(callable $call): mixed
    {
        try {
            return $call();
        } catch (QueryException $exception) {
            if ($exception->getCode() === 'P0001'
                && preg_match('/ERROR:\s+([a-z_]+): (.+?)(?:\n|CONTEXT|\(Connection|$)/', $exception->getMessage(), $match) === 1
                && isset(self::REFUSALS[$match[1]])) {
                throw new ApiProblem(self::REFUSALS[$match[1]], 'evaluation_'.$match[1], trim($match[2]));
            }

            throw $exception;
        }
    }
}
