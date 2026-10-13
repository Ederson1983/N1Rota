<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Consulta da trilha de auditoria administrativa (somente leitura). */
final class AdminAuditController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'action' => ['nullable', 'string', 'max:60'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
        ]);

        $page = DB::table('core.admin_audit_log as log')
            ->leftJoin('core.admin_users as admin', 'admin.id', '=', 'log.admin_user_id')
            ->when($filters['action'] ?? null, fn ($query, string $action) => $query->where('log.action', $action))
            ->orderByDesc('log.created_at')
            ->orderByDesc('log.id')
            ->select(['log.id', 'log.action', 'log.target_type', 'log.target_id', 'log.details', 'log.ip_address', 'log.created_at', 'admin.name as admin_name'])
            ->paginate(30, page: (int) ($filters['page'] ?? 1));

        return response()->json([
            'data' => collect($page->items())->map(fn (object $row) => [
                'id' => $row->id,
                'action' => $row->action,
                'admin_name' => $row->admin_name,
                'target_type' => $row->target_type,
                'target_id' => $row->target_id,
                'details' => json_decode((string) $row->details, true),
                'ip_address' => $row->ip_address,
                'created_at' => $row->created_at,
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'total' => $page->total(),
            ],
        ]);
    }
}
