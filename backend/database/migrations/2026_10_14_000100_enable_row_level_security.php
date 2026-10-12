<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * ADR-0007: Row-Level Security nas tabelas financeiras e de veículos.
 *
 * Separa as identidades: esta migration roda com a identidade dona do schema
 * e concede à identidade de runtime apenas DML. A role de runtime é criada
 * sem LOGIN quando ainda não existe; senha e LOGIN vêm do comando
 * n1rota:db:provision-runtime-role. Nenhum dado é alterado.
 */
return new class extends Migration
{
    private const SCHEMAS = ['public', 'core', 'finance', 'vehicle'];

    private const TENANT_TABLES = [
        'finance.driver_profiles',
        'finance.earnings',
        'finance.operating_expenses',
        'finance.financial_settings',
        'finance.financial_goals',
        'finance.personal_expenses',
        'finance.personal_expense_payments',
        'finance.debts',
        'finance.debt_installments',
        'finance.mei_records',
        'vehicle.rental_settings',
        'vehicle.rental_payments',
        'vehicle.vehicles',
        'vehicle.maintenance_records',
    ];

    public function up(): void
    {
        $role = $this->runtimeRole();

        DB::statement(<<<SQL
            do \$\$ begin
                if not exists (select from pg_roles where rolname = '{$role}') then
                    create role {$role} nologin nosuperuser nobypassrls nocreatedb nocreaterole noreplication;
                end if;
            end \$\$
            SQL);

        $attributes = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = ?', [$role]);

        if ($attributes->rolsuper || $attributes->rolbypassrls) {
            throw new RuntimeException("A role de runtime [{$role}] não pode ser superusuária nem ter BYPASSRLS.");
        }

        $schemas = implode(', ', self::SCHEMAS);

        DB::statement("grant usage on schema {$schemas} to {$role}");
        DB::statement("grant select, insert, update, delete on all tables in schema {$schemas} to {$role}");
        DB::statement("grant usage, select on all sequences in schema {$schemas} to {$role}");
        DB::statement("alter default privileges in schema {$schemas} grant select, insert, update, delete on tables to {$role}");
        DB::statement("alter default privileges in schema {$schemas} grant usage, select on sequences to {$role}");
        // O histórico de migrations é exclusivo da identidade de migrations.
        DB::statement("revoke all on table public.migrations from {$role}");

        foreach (self::TENANT_TABLES as $table) {
            RowLevelSecurity::enable($table);
        }
    }

    public function down(): void
    {
        $role = $this->runtimeRole();

        foreach (self::TENANT_TABLES as $table) {
            RowLevelSecurity::disable($table);
        }

        if (DB::scalar('select count(*) from pg_roles where rolname = ?', [$role]) === 0) {
            return;
        }

        $schemas = implode(', ', self::SCHEMAS);

        DB::statement("alter default privileges in schema {$schemas} revoke all on tables from {$role}");
        DB::statement("alter default privileges in schema {$schemas} revoke all on sequences from {$role}");
        DB::statement("revoke all on all tables in schema {$schemas} from {$role}");
        DB::statement("revoke all on all sequences in schema {$schemas} from {$role}");
        DB::statement("revoke usage on schema {$schemas} from {$role}");
    }

    private function runtimeRole(): string
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        if ($role === DB::scalar('select current_user')) {
            throw new RuntimeException('A identidade de runtime precisa ser diferente da identidade de migrations.');
        }

        return $role;
    }
};
