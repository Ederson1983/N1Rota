<?php

namespace App\Domain\Finance\Enums;

/**
 * Modalidade operacional preservada do Rota Livre: carro próprio (owner)
 * ou carro alugado (renter). Cada perfil mantém histórico financeiro separado.
 */
enum ProfileType: string
{
    case Owner = 'owner';
    case Renter = 'renter';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Carro próprio',
            self::Renter => 'Carro alugado',
        };
    }
}
