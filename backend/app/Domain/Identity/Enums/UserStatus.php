<?php

namespace App\Domain\Identity\Enums;

enum UserStatus: string
{
    case Active = 'active';
    case PendingActivation = 'pending_activation';
    case Suspended = 'suspended';
    /** Exclusão confirmada pelo titular; acesso encerrado, aguardando processamento. */
    case DeletionRequested = 'deletion_requested';
    /** Identidade anonimizada após o processamento da exclusão. */
    case Deleted = 'deleted';
}
