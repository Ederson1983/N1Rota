<?php

namespace App\Domain\Billing\Enums;

enum PlanStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Retired = 'retired';
}
