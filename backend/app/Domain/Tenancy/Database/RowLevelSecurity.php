<?php

namespace App\Domain\Tenancy\Database;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * DDL de Row-Level Security para tabelas pertencentes a tenants.
 *
 * Toda tabela com tenant_id nos schemas de config('n1rota.database.rls_schemas')
 * deve chamar enable() na migration que a cria; o teste de schema e o comando
 * n1rota:db:verify-rls recusam tabelas sem política.
 */
final class RowLevelSecurity
{
    public const POLICY = 'tenant_isolation';

    /**
     * USING filtra leituras, UPDATE e DELETE; WITH CHECK barra gravações de
     * outro tenant. Sem app.tenant_id a expressão é nula: nenhuma linha passa.
     * FORCE aplica a política inclusive ao dono da tabela.
     */
    public static function enable(string $table): void
    {
        $qualified = self::qualified($table);
        $predicate = "tenant_id = nullif(current_setting('".TenantTransaction::SETTING."', true), '')::uuid";

        DB::statement("alter table {$qualified} enable row level security");
        DB::statement("alter table {$qualified} force row level security");
        DB::statement('drop policy if exists '.self::POLICY." on {$qualified}");
        DB::statement('create policy '.self::POLICY." on {$qualified} using ({$predicate}) with check ({$predicate})");
    }

    public static function disable(string $table): void
    {
        $qualified = self::qualified($table);

        DB::statement('drop policy if exists '.self::POLICY." on {$qualified}");
        DB::statement("alter table {$qualified} no force row level security");
        DB::statement("alter table {$qualified} disable row level security");
    }

    private static function qualified(string $table): string
    {
        if (preg_match('/^[a-z_]+\.[a-z_]+$/', $table) !== 1) {
            throw new InvalidArgumentException("Tabela inválida para RLS: [{$table}].");
        }

        return $table;
    }
}
