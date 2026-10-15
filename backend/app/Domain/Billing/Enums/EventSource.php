<?php

namespace App\Domain\Billing\Enums;

/** Origem de uma transição registrada no histórico da assinatura. */
enum EventSource: string
{
    case System = 'system';
    case Provider = 'provider';
    case User = 'user';
    // Ação da equipe Nissitech no painel (sempre auditada).
    case Admin = 'admin';
}
