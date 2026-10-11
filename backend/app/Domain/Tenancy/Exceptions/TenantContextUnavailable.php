<?php

namespace App\Domain\Tenancy\Exceptions;

use RuntimeException;

/**
 * Lançada quando uma operação tenant-bound é executada sem tenant autorizado.
 * Garante a falha segura exigida pelo doc. mestre §5.1.
 */
final class TenantContextUnavailable extends RuntimeException
{
    public static function forQuery(string $model): self
    {
        return new self("Consulta a [{$model}] sem contexto de tenant autorizado.");
    }

    public static function forWrite(string $model): self
    {
        return new self("Gravação em [{$model}] sem contexto de tenant autorizado.");
    }

    public static function notResolved(): self
    {
        return new self('Nenhum tenant autorizado foi resolvido para esta operação.');
    }
}
