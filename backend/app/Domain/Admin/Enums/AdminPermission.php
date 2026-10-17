<?php

namespace App\Domain\Admin\Enums;

/** Ações sensíveis do painel; a leitura de dados comerciais não exige permissão extra. */
enum AdminPermission: string
{
    case ManageAccounts = 'manage_accounts';
    case WriteNotes = 'write_notes';
    case ManageSubscriptions = 'manage_subscriptions';
    case HandlePrivacyRequests = 'handle_privacy_requests';
    case ManagePlans = 'manage_plans';
    case ManageLegalDocuments = 'manage_legal_documents';
    case ManageEvaluations = 'manage_evaluations';
}
