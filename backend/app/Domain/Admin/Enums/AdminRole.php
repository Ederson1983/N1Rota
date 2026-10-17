<?php

namespace App\Domain\Admin\Enums;

/**
 * Papéis da equipe Nissitech (menor privilégio):
 * - viewer: consulta clientes, assinaturas, financeiro, indicadores e auditoria;
 * - manager: além disso, suspende contas, registra observações, cancela
 *   assinaturas, atende pedidos de privacidade e concede/revoga acessos do
 *   Programa de Avaliação;
 * - owner: além disso, gerencia planos e documentos legais.
 * Nenhum papel acessa registros financeiros particulares dos motoristas.
 */
enum AdminRole: string
{
    case Viewer = 'viewer';
    case Manager = 'manager';
    case Owner = 'owner';

    public function can(AdminPermission $permission): bool
    {
        return in_array($permission, $this->permissions(), true);
    }

    /** @return list<AdminPermission> */
    public function permissions(): array
    {
        $manager = [
            AdminPermission::ManageAccounts,
            AdminPermission::WriteNotes,
            AdminPermission::ManageSubscriptions,
            AdminPermission::HandlePrivacyRequests,
            AdminPermission::ManageEvaluations,
        ];

        return match ($this) {
            self::Viewer => [],
            self::Manager => $manager,
            self::Owner => [...$manager, AdminPermission::ManagePlans, AdminPermission::ManageLegalDocuments],
        };
    }

    public function canManageAccounts(): bool
    {
        return $this->can(AdminPermission::ManageAccounts);
    }

    public function label(): string
    {
        return match ($this) {
            self::Viewer => 'Consulta',
            self::Manager => 'Gestor',
            self::Owner => 'Proprietário',
        };
    }
}
