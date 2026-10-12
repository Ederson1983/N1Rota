<?php

namespace App\Domain\Tenancy\Database;

use Illuminate\Support\Facades\DB;

/**
 * Auditoria do Row-Level Security vista pela própria conexão de runtime:
 * atributos da role, posse de objetos e políticas das tabelas de tenant.
 */
final class RlsAudit
{
    /**
     * @return array{role: string, tables: list<array{table: string, enabled: bool, forced: bool, has_policy: bool}>, problems: list<string>}
     */
    public function run(): array
    {
        $connection = DB::connection(config('n1rota.database.runtime_connection'));
        $schemas = config('n1rota.database.rls_schemas');
        $placeholders = implode(', ', array_fill(0, count($schemas), '?'));
        $problems = [];

        $role = $connection->selectOne(
            'select current_user as name, rolsuper, rolbypassrls from pg_roles where rolname = current_user',
        );

        if ($role->rolsuper) {
            $problems[] = "A role [{$role->name}] é superusuária: o RLS seria ignorado.";
        }

        if ($role->rolbypassrls) {
            $problems[] = "A role [{$role->name}] tem BYPASSRLS.";
        }

        $owned = $connection->scalar(
            "select count(*) from pg_class c join pg_namespace n on n.oid = c.relnamespace
             where c.relowner = (select oid from pg_roles where rolname = current_user)
               and n.nspname not in ('pg_catalog', 'information_schema') and n.nspname not like 'pg_%'",
        );

        if ((int) $owned > 0) {
            $problems[] = "A role [{$role->name}] é dona de {$owned} objeto(s); o dono deve ser a identidade de migrations.";
        }

        $tables = array_map(fn (object $row) => [
            'table' => $row->table_name,
            'enabled' => (bool) $row->enabled,
            'forced' => (bool) $row->forced,
            'has_policy' => (bool) $row->has_policy,
        ], $connection->select(
            "select n.nspname || '.' || c.relname as table_name,
                    c.relrowsecurity as enabled,
                    c.relforcerowsecurity as forced,
                    exists (select 1 from pg_policy p where p.polrelid = c.oid and p.polname = ?) as has_policy
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where c.relkind = 'r' and n.nspname in ({$placeholders})
               and exists (select 1 from pg_attribute a where a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped)
             order by 1",
            [RowLevelSecurity::POLICY, ...$schemas],
        ));

        foreach ($tables as $table) {
            if (! $table['enabled'] || ! $table['forced'] || ! $table['has_policy']) {
                $problems[] = "Tabela {$table['table']} sem RLS forçado com a política ".RowLevelSecurity::POLICY.'.';
            }
        }

        if ($tables === []) {
            $problems[] = 'Nenhuma tabela de tenant encontrada: migrations aplicadas?';
        }

        return ['role' => $role->name, 'tables' => $tables, 'problems' => $problems];
    }
}
