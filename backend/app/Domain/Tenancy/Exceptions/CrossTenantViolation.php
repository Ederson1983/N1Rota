<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/**
 * Tentativa de gravar ou mover um registro para um tenant diferente do
 * contexto autorizado. Indica falha de programação ou ataque; nunca é ignorada.
 */
final class CrossTenantViolation extends RuntimeException
{
    public static function onCreate(string $model): self
    {
        return new self("Criação de [{$model}] com tenant_id diferente do contexto autorizado.");
    }

    public static function onTenantChange(string $model): self
    {
        return new self("Alteração de tenant_id em [{$model}] não é permitida.");
    }
}
