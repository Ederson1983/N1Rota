<?php

namespace App\Domain\Finance\Enums;

/** Plataformas do formulário de ganhos do Rota Livre (Uber, 99, InDrive, Particular). */
enum Platform: string
{
    case Uber = 'uber';
    case NinetyNine = 'ninety_nine';
    case InDrive = 'indrive';
    case Private = 'private';

    public function label(): string
    {
        return match ($this) {
            self::Uber => 'Uber',
            self::NinetyNine => '99',
            self::InDrive => 'InDrive',
            self::Private => 'Particular',
        };
    }
}
