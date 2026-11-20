<?php

namespace App\Domain\Privacy\Actions;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Privacy\Models\PrivacyRequest;
use App\Domain\Tenancy\Database\TenantTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Executa uma exclusão confirmada cujo prazo venceu:
 * - apaga os registros financeiros e de veículo do tenant (sob o RLS dele);
 * - preserva os registros de cobrança (possível retenção fiscal);
 * - anonimiza a identidade, o tenant e o vínculo (nada é apagado do core).
 */
final class ProcessAccountDeletion
{
    /** Ordem de filhos para pais, respeitando as FKs compostas. */
    private const TENANT_TABLES = [
        // Suporte: anexos e mensagens antes dos protocolos (FK). O retorno já entregue pela Central não guarda dados do titular.
        'support.attachments',
        'support.messages',
        'support.tickets',
        'finance.personal_expense_payments',
        'finance.personal_expenses',
        'finance.debt_installments',
        'finance.debts',
        'finance.earnings',
        'finance.operating_expenses',
        'finance.financial_settings',
        'finance.financial_goals',
        'finance.mei_records',
        'finance.mei_annual_limits',
        'vehicle.maintenance_records',
        'vehicle.vehicles',
        'vehicle.rental_payments',
        'vehicle.rental_settings',
        'finance.driver_profiles',
    ];

    public function __construct(private readonly TenantTransaction $tenantTransaction) {}

    public function handle(PrivacyRequest $request): void
    {
        DB::transaction(function () use ($request): void {
            if ($request->tenant_id !== null) {
                $this->tenantTransaction->run($request->tenant_id, function () use ($request): void {
                    // Arquivos dos anexos do suporte (disco privado) saem junto com as linhas.
                    Storage::disk('local')->deleteDirectory('support-attachments/'.$request->tenant_id);
                    foreach (self::TENANT_TABLES as $table) {
                        DB::table($table)->delete();
                    }
                });

                // Avaliações do Programa de Avaliação (conteúdo pessoal); a concessão fica.
                DB::scalar('select evaluation.erase_tenant_feedback(?)', [$request->tenant_id]);

                DB::table('core.tenants')->where('id', $request->tenant_id)->update([
                    'display_name' => 'Conta excluída',
                    'status' => 'closed',
                    'updated_at' => now(),
                ]);
                DB::table('core.tenant_memberships')->where('tenant_id', $request->tenant_id)->update([
                    'status' => 'revoked',
                    'updated_at' => now(),
                ]);
            }

            DB::table('core.users')->where('id', $request->user_id)->update([
                'name' => 'Conta excluída',
                'email' => 'excluido+'.$request->user_id.'@anonimizado.invalid',
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'email_verified_at' => null,
                'phone' => null,
                'last_seen_at' => null,
                'status' => UserStatus::Deleted->value,
                'updated_at' => now(),
            ]);

            $request->forceFill([
                'status' => PrivacyRequest::COMPLETED,
                'completed_at' => now(),
                'note' => 'Dados financeiros, de veículo e avaliações apagados; registros de cobrança preservados.',
            ])->save();
        });
    }
}
