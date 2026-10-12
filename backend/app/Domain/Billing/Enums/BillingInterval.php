<?php

namespace App\Domain\Billing\Enums;

enum BillingInterval: string
{
    case Month = 'month';
    case Year = 'year';
}
