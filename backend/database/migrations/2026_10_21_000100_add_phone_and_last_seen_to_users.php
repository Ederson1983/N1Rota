<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Telefone/WhatsApp opcional e última atividade do motorista.
 *
 * - core.users.phone: opcional, E.164 brasileiro (+55 DDD número). Contato com o
 *   titular; nunca publicidade ou envio automático.
 * - core.users.last_seen_at: um único horário por usuário (sem histórico de
 *   navegação), gravado no máximo uma vez por minuto em requisições autenticadas.
 *
 * Aditiva: colunas nulas, contas existentes seguem sem telefone e sem atividade.
 * Leitura do painel por funções SECURITY DEFINER (mesmo padrão do read model).
 */
return new class extends Migration
{
    private const FUNCTIONS = [
        'admin.account_contact(uuid)',
        'admin.driver_activity(timestamptz)',
    ];

    public function up(): void
    {
        DB::statement('alter table core.users add column phone varchar(16) null');
        DB::statement("alter table core.users add constraint users_phone_e164_check check (phone is null or phone ~ '^\\+55[1-9][1-9][0-9]{8,9}$')");
        DB::statement('alter table core.users add column last_seen_at timestamptz null');
        DB::statement('create index users_last_seen_at_index on core.users (last_seen_at) where last_seen_at is not null');

        DB::statement(<<<'SQL'
            create or replace function admin.account_contact(p_user_id uuid)
            returns table (phone text, last_seen_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, core
            as $$
                select u.phone::text, u.last_seen_at from core.users u where u.id = p_user_id
            $$
            SQL);

        // "Agora" = atividade autenticada nos últimos 5 minutos (não é presença em tempo
        // real). "Hoje" = desde 00h de Brasília. Só motoristas (admins são outra tabela).
        DB::statement(<<<'SQL'
            create or replace function admin.driver_activity(p_now timestamptz)
            returns table (active_now bigint, active_today bigint)
            language sql stable security definer set search_path = pg_catalog, core
            as $$
                select
                    count(*) filter (where u.last_seen_at > p_now - interval '5 minutes'),
                    count(*) filter (where u.last_seen_at >= (date_trunc('day', p_now at time zone 'America/Sao_Paulo') at time zone 'America/Sao_Paulo'))
                from core.users u
                where u.status <> 'deleted' and u.last_seen_at is not null and u.last_seen_at <= p_now
            $$
            SQL);

        $role = $this->runtimeRole();
        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to {$role}");
        }
    }

    public function down(): void
    {
        // Telefones informados pelos titulares não são descartados por rollback.
        if (DB::scalar('select count(*) from core.users where phone is not null') > 0) {
            throw new RuntimeException('Há telefones cadastrados: rollback recusado para não perder dados.');
        }

        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }
        DB::statement('drop index if exists core.users_last_seen_at_index');
        DB::statement('alter table core.users drop constraint if exists users_phone_e164_check');
        DB::statement('alter table core.users drop column if exists last_seen_at');
        DB::statement('alter table core.users drop column if exists phone');
    }

    private function runtimeRole(): string
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        return $role;
    }
};
