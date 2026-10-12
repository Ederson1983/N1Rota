<?php

namespace App\Domain\Billing\Enums;

/**
 * Acesso do tenant aos módulos. Em read_only o titular continua consultando,
 * exportando, corrigindo e excluindo os próprios dados (LGPD art. 18).
 */
enum AccessLevel: string
{
    case Full = 'full';
    case ReadOnly = 'read_only';
}
