<?php

namespace App\Domain\Tenancy\Enums;

/**
 * Papel do usuário dentro de um tenant. Na fase atual cada motorista é o
 * titular (owner) do próprio tenant; papéis adicionais exigirão migration.
 */
enum MembershipRole: string
{
    case Owner = 'owner';
}
