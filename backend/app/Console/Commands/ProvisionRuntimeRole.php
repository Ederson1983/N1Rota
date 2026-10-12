<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Cria ou ajusta a role de runtime do PostgreSQL (ADR-0007): LOGIN com a
 * senha configurada e, sempre, sem SUPERUSER, BYPASSRLS, CREATEDB, CREATEROLE
 * ou REPLICATION. Executa com a identidade de migrations; é idempotente.
 */
final class ProvisionRuntimeRole extends Command
{
    protected $signature = 'n1rota:db:provision-runtime-role';

    protected $description = 'Cria/ajusta a role de runtime do PostgreSQL sem privilégios de bypass do RLS';

    public function handle(): int
    {
        $runtime = config('database.connections.'.config('n1rota.database.runtime_connection'));
        $role = (string) $runtime['username'];
        $password = (string) $runtime['password'];
        $owner = DB::connection(config('n1rota.database.migrations_connection'));

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            $this->error("Nome de role inválido: [{$role}].");

            return self::FAILURE;
        }

        if ($role === $owner->scalar('select current_user')) {
            $this->error('A identidade de runtime precisa ser diferente da identidade de migrations.');

            return self::FAILURE;
        }

        if (strlen($password) < 16) {
            $this->error('Defina DB_PASSWORD (runtime) com pelo menos 16 caracteres.');

            return self::FAILURE;
        }

        $exists = (int) $owner->scalar('select count(*) from pg_roles where rolname = ?', [$role]) > 0;
        $quoted = $owner->getPdo()->quote($password);
        $attributes = 'login nosuperuser nobypassrls nocreatedb nocreaterole noreplication';

        $owner->statement($exists
            ? "alter role {$role} with {$attributes} password {$quoted}"
            : "create role {$role} with {$attributes} password {$quoted}");

        $this->info(($exists ? 'Role ajustada: ' : 'Role criada: ').$role.' (sem BYPASSRLS).');

        return self::SUCCESS;
    }
}
