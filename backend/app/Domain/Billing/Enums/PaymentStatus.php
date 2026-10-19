<?php

namespace App\Domain\Billing\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Refunded = 'refunded';
    // Cobrança excluída no provedor antes de ser paga (nunca será cobrada).
    case Canceled = 'canceled';
}
