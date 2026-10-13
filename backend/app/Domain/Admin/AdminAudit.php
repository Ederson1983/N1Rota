<?php

namespace App\Domain\Admin;

use App\Domain\Admin\Models\AdminUser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Trilha de auditoria das operações administrativas (core.admin_audit_log),
 * somente inclusão: a role de runtime não tem UPDATE nem DELETE na tabela.
 * Registre o que foi feito e sobre quem, nunca dados financeiros.
 */
final class AdminAudit
{
    public function __construct(private readonly Request $request) {}

    /** @param  array<string, scalar|null>  $details */
    public function record(
        ?AdminUser $admin,
        string $action,
        ?string $targetType = null,
        ?string $targetId = null,
        array $details = [],
    ): void {
        DB::table('core.admin_audit_log')->insert([
            'id' => (string) Str::uuid7(),
            'admin_user_id' => $admin?->getKey(),
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'ip_address' => $this->request->ip(),
            'user_agent' => Str::limit((string) $this->request->userAgent(), 250, ''),
        ]);
    }
}
