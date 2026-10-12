<?php

namespace App\Domain\Tenancy\Database;

use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\Models\TenantMembership;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Throwable;

/**
 * Executa trabalho sob o tenant informado, também no PostgreSQL.
 *
 * As políticas de Row-Level Security comparam tenant_id com o parâmetro
 * app.tenant_id, aqui definido com escopo de transação (set_config local):
 * ao fim do commit ou rollback o PostgreSQL o descarta, então conexões
 * reutilizadas (workers, pooling) nunca herdam o tenant anterior. Fora desta
 * classe o parâmetro fica vazio e as políticas não devolvem nenhuma linha.
 */
final class TenantTransaction
{
    public const SETTING = 'app.tenant_id';

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $context,
    ) {}

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  (callable(T): bool)|null  $shouldCommit  falso desfaz a transação e devolve o resultado
     * @return T
     */
    public function run(string $tenantId, callable $callback, ?callable $shouldCommit = null): mixed
    {
        $connection = $this->connection();
        $connection->beginTransaction();

        try {
            $previous = $this->current($connection);
            $this->apply($connection, $tenantId);

            $result = $callback();

            if ($shouldCommit !== null && ! $shouldCommit($result)) {
                $connection->rollBack();

                return $result;
            }

            // Em transação aninhada (savepoint) o valor local sobreviveria ao
            // release; restaurar mantém o tenant externo intacto.
            $this->apply($connection, $previous);
            $connection->commit();

            return $result;
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }
    }

    /**
     * Contexto completo (aplicação + banco) para jobs, comandos e testes.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function runAs(Tenant $tenant, TenantMembership $membership, callable $callback): mixed
    {
        return $this->context->runAs(
            $tenant,
            $membership,
            fn () => $this->run($tenant->getKey(), $callback),
        );
    }

    /** Tenant visível às políticas na conexão corrente ("" quando ausente). */
    public function currentTenantId(): string
    {
        return $this->current($this->connection());
    }

    /** A conexão padrão: a mesma usada pelos models da operação corrente. */
    private function connection(): ConnectionInterface
    {
        return $this->database->connection();
    }

    private function current(ConnectionInterface $connection): string
    {
        return (string) $connection->scalar('select current_setting(?, true)', [self::SETTING]);
    }

    private function apply(ConnectionInterface $connection, string $tenantId): void
    {
        $connection->select('select set_config(?, ?, true)', [self::SETTING, $tenantId]);
    }
}
