<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminPermission;
use App\Http\Controllers\Api\V1\Admin\Concerns\AdminRequests;
use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Observações comerciais da equipe sobre um cliente ou uma assinatura.
 * Somente inclusão (a role de runtime não altera nem apaga), com autor e data.
 */
final class AdminNoteController extends Controller
{
    use AdminRequests;

    private const TARGETS = ['account', 'subscription'];

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'target_type' => ['required', Rule::in(self::TARGETS)],
            'target_id' => ['required', 'uuid'],
        ]);

        $notes = DB::select(
            'select n.id, n.body, n.created_at, a.name as author from core.admin_notes n
               join core.admin_users a on a.id = n.admin_user_id
              where n.target_type = ? and n.target_id = ? order by n.created_at desc limit 100',
            [$data['target_type'], $data['target_id']],
        );

        return response()->json(['data' => array_map(fn (object $note): array => [
            'id' => $note->id,
            'body' => $note->body,
            'author' => $note->author,
            'created_at' => CarbonImmutable::parse($note->created_at)->toIso8601String(),
        ], $notes)]);
    }

    public function store(Request $request, AdminAudit $audit): JsonResponse
    {
        $admin = $this->requirePermission($request, AdminPermission::WriteNotes);
        $data = $request->validate([
            'target_type' => ['required', Rule::in(self::TARGETS)],
            'target_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'min:3', 'max:1000'],
        ], attributes: ['body' => 'observação']);

        $exists = $data['target_type'] === 'account'
            ? DB::selectOne('select 1 from admin.list_customers(null, null, null, null, null, 1, 0, ?)', [$data['target_id']])
            : DB::selectOne('select 1 from admin.list_subscriptions(null, null, null, null, 1, 0, ?)', [$data['target_id']]);
        abort_if($exists === null, 404);

        $id = (string) Str::uuid7();
        DB::table('core.admin_notes')->insert([
            'id' => $id,
            'admin_user_id' => $admin->getKey(),
            'target_type' => $data['target_type'],
            'target_id' => $data['target_id'],
            'body' => trim($data['body']),
        ]);
        // O texto fica na observação; a auditoria registra só o fato.
        $audit->record($admin, 'admin.note_added', $data['target_type'], $data['target_id'], ['note_id' => $id]);

        return response()->json(['data' => [
            'id' => $id,
            'body' => trim($data['body']),
            'author' => $admin->name,
            'created_at' => now()->toIso8601String(),
        ]], 201);
    }
}
