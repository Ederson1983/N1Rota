<?php

namespace App\Domain\Admin\Enums;

/**
 * Papéis da equipe Nissitech (menor privilégio):
 * - viewer: consulta contas, assinaturas, indicadores e auditoria;
 * - manager: além disso, suspende e reativa contas.
 * Nenhum papel acessa registros financeiros dos motoristas.
 */
enum AdminRole: string
{
    case Viewer = 'viewer';
    case Manager = 'manager';

    public function canManageAccounts(): bool
    {
        return $this === self::Manager;
    }
}
