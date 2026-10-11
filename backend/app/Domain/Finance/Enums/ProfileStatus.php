<?php

namespace App\Domain\Finance\Enums;

enum ProfileStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}
