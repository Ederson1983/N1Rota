<?php

namespace App\Domain\Privacy;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Database\RlsAudit;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/**
 * Portabilidade (LGPD art. 18, V): todos os dados do titular em JSON.
 *
 * Percorre toda tabela de tenant protegida por RLS — tabelas futuras entram
 * sem alteração aqui — e lê sob o tenant da requisição, de modo que o
 * próprio banco garante que só os dados do titular saem no arquivo.
 */
final class PersonalDataExport
{
    public const FORMAT_VERSION = 1;

    private const HIDDEN_USER_COLUMNS = ['password', 'remember_token'];

    public function __construct(
        private readonly TenantContext $context,
        private readonly RlsAudit $audit,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user): array
    {
        $tenantId = $this->context->tenantId();
        $tables = array_column($this->audit->run()['tables'], 'table');

        $data = [];
        foreach ($tables as $table) {
            $data[$table] = DB::table($table)->orderBy('id')->get()->all();
        }

        return [
            'format_version' => self::FORMAT_VERSION,
            'generated_at' => now()->toIso8601String(),
            'controller' => 'Nissitech Soluções em Software LTDA. — CNPJ 67.935.753/0001-60',
            'account' => collect((array) DB::table('core.users')->where('id', $user->id)->first())
                ->except(self::HIDDEN_USER_COLUMNS)
                ->all(),
            'tenant' => DB::table('core.tenants')->where('id', $tenantId)->first(),
            'memberships' => DB::table('core.tenant_memberships')->where('user_id', $user->id)->get()->all(),
            'privacy_requests' => DB::table('core.privacy_requests')
                ->where('user_id', $user->id)
                ->select(['id', 'type', 'status', 'created_at', 'confirmed_at', 'completed_at'])
                ->get()
                ->all(),
            'data' => $data,
        ];
    }
}
