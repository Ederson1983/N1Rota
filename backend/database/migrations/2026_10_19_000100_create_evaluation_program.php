<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Programa de Avaliação: acesso experimental concedido pela equipe a contas
 * reais (15 ou 30 dias, sem cobrança, sem renovação) e avaliações dos
 * participantes.
 *
 * - evaluation.grants: um registro por concessão (RLS por tenant). O titular
 *   só lê; concessão e revogação passam pelas funções admin.* (SECURITY
 *   DEFINER), que validam conta, e-mail confirmado, assinatura paga, vaga e
 *   duplicidade sob trava de transação (ativações concorrentes).
 * - evaluation.feedback: somente inclusão. Cada envio é uma nova versão; o
 *   runtime não tem UPDATE nem DELETE e o painel só lê.
 * O direito de acesso vence pela data (SubscriptionAccess), sem depender do
 * scheduler.
 */
return new class extends Migration
{
    private const FUNCTIONS = [
        'admin.evaluation_find_account(text, timestamptz)',
        'admin.evaluation_grants(integer, integer, timestamptz)',
        'admin.evaluation_active_count(timestamptz)',
        'admin.grant_evaluation(uuid, integer, uuid, integer, timestamptz)',
        'admin.revoke_evaluation(uuid, uuid, text, timestamptz)',
        'admin.evaluation_feedback(integer, integer)',
        'evaluation.erase_tenant_feedback(uuid)',
    ];

    public function up(): void
    {
        DB::statement('create schema if not exists evaluation');

        DB::statement(<<<'SQL'
            create table evaluation.grants (
                id uuid primary key default gen_random_uuid(),
                tenant_id uuid not null references core.tenants (id) on delete restrict,
                user_id uuid not null references core.users (id) on delete restrict,
                days smallint not null check (days in (15, 30)),
                starts_at timestamptz not null,
                ends_at timestamptz not null,
                granted_by uuid not null references core.admin_users (id) on delete restrict,
                revoked_at timestamptz,
                revoked_by uuid references core.admin_users (id) on delete restrict,
                revoke_reason text check (char_length(revoke_reason) <= 300),
                created_at timestamptz not null default now(),
                check (ends_at > starts_at),
                check ((revoked_at is null) = (revoked_by is null)),
                unique (tenant_id, id)
            )
            SQL);
        DB::statement('create index evaluation_grants_open on evaluation.grants (ends_at) where revoked_at is null');
        DB::statement('create index evaluation_grants_tenant on evaluation.grants (tenant_id, created_at desc)');

        DB::statement(<<<'SQL'
            create table evaluation.feedback (
                id uuid primary key default gen_random_uuid(),
                tenant_id uuid not null,
                grant_id uuid not null,
                user_id uuid not null references core.users (id) on delete restrict,
                version integer not null check (version >= 1),
                overall smallint not null check (overall between 1 and 5),
                ease smallint not null check (ease between 1 and 5),
                features text not null check (features in ('yes', 'partial', 'no')),
                difficulties text check (char_length(difficulties) <= 2000),
                suggestions text check (char_length(suggestions) <= 2000),
                comment text check (char_length(comment) <= 2000),
                created_at timestamptz not null default now(),
                foreign key (tenant_id, grant_id) references evaluation.grants (tenant_id, id) on delete restrict,
                unique (grant_id, version)
            )
            SQL);

        RowLevelSecurity::enable('evaluation.grants');
        RowLevelSecurity::enable('evaluation.feedback');

        $this->createFunctions();
        $this->createErasureFunction();
        $this->grantRuntime();
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }
        DB::statement('drop table if exists evaluation.feedback');
        DB::statement('drop table if exists evaluation.grants');
        DB::statement('drop schema if exists evaluation');
    }

    private function createFunctions(): void
    {
        // O instante (p_now) vem da aplicação: uma só referência de tempo para
        // concessão, vencimento e SubscriptionAccess.
        // Estado de uma concessão em um instante (mesma regra do backend).
        $status = "case when g.revoked_at is not null then 'revoked' when p_now < g.starts_at then 'pending' when p_now < g.ends_at then 'active' else 'expired' end";
        // Assinatura que já dá acesso completo (mesma regra de SubscriptionAccess).
        $paid = "exists (select 1 from billing.subscriptions s where s.tenant_id = m.tenant_id and s.status = 'active'
                   and (s.current_period_end is null or p_now < s.current_period_end)
                   and (s.cancel_at is null or p_now < s.cancel_at))";

        DB::statement(<<<SQL
            create or replace function admin.evaluation_find_account(p_email text, p_now timestamptz)
            returns table (
                user_id uuid, name text, email text, user_status text, email_verified boolean, created_at timestamptz,
                tenant_id uuid, subscription_status text, has_paid_access boolean,
                current_grant_id uuid, current_grant_status text, current_grant_ends_at timestamptz, grants_count integer
            )
            language sql stable security definer set search_path = pg_catalog, core, billing, evaluation
            as \$\$
                select u.id, u.name::text, u.email::text, u.status::text, u.email_verified_at is not null, u.created_at,
                       m.tenant_id,
                       (select s.status::text from billing.subscriptions s where s.tenant_id = m.tenant_id
                         order by (s.status in ('canceled', 'expired')), s.created_at desc limit 1),
                       {$paid},
                       cg.id, cg.status, cg.ends_at,
                       (select count(*)::integer from evaluation.grants x where x.tenant_id = m.tenant_id)
                from core.users u
                left join core.tenant_memberships m on m.user_id = u.id and m.role = 'owner'
                left join lateral (
                    select g.id, {$status} as status, g.ends_at from evaluation.grants g
                    where g.tenant_id = m.tenant_id order by g.created_at desc limit 1
                ) cg on true
                where u.email = lower(trim(p_email))
            \$\$
            SQL);

        DB::statement(<<<SQL
            create or replace function admin.evaluation_grants(p_limit integer, p_offset integer, p_now timestamptz)
            returns table (
                id uuid, user_id uuid, user_name text, user_email text, days smallint, status text,
                starts_at timestamptz, ends_at timestamptz, granted_by_name text, revoked_at timestamptz,
                revoked_by_name text, revoke_reason text, created_at timestamptz, feedback_versions integer, total_count bigint
            )
            language sql stable security definer set search_path = pg_catalog, core, evaluation
            as \$\$
                select g.id, g.user_id, u.name::text, u.email::text, g.days, {$status}, g.starts_at, g.ends_at,
                       ga.name::text, g.revoked_at, gr.name::text, g.revoke_reason, g.created_at,
                       (select count(*)::integer from evaluation.feedback f where f.grant_id = g.id),
                       count(*) over ()
                from evaluation.grants g
                join core.users u on u.id = g.user_id
                join core.admin_users ga on ga.id = g.granted_by
                left join core.admin_users gr on gr.id = g.revoked_by
                order by g.created_at desc, g.id
                limit least(greatest(p_limit, 1), 100) offset greatest(p_offset, 0)
            \$\$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.evaluation_active_count(p_now timestamptz)
            returns integer
            language sql stable security definer set search_path = pg_catalog, evaluation
            as $$
                select count(*)::integer from evaluation.grants g
                where g.revoked_at is null and g.starts_at <= p_now and p_now < g.ends_at
            $$
            SQL);

        DB::statement(<<<SQL
            create or replace function admin.grant_evaluation(p_user_id uuid, p_days integer, p_admin_id uuid, p_max_active integer, p_now timestamptz)
            returns uuid
            language plpgsql security definer set search_path = pg_catalog, core, billing, evaluation
            as \$\$
            declare
                v_user record;
                v_tenant uuid;
                v_id uuid;
            begin
                -- Uma concessão por vez em todo o sistema: contagem de vagas e
                -- verificação de duplicidade não sofrem corrida.
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));

                if p_days not in (15, 30) then
                    raise exception 'invalid_days: A duração deve ser de 15 ou 30 dias.';
                end if;
                if not exists (select 1 from core.admin_users a where a.id = p_admin_id and a.status = 'active') then
                    raise exception 'forbidden: Administrador inválido.';
                end if;

                select u.id, u.status, u.email_verified_at into v_user from core.users u where u.id = p_user_id;
                if not found then
                    raise exception 'not_found: Conta não encontrada.';
                end if;
                if v_user.status <> 'active' then
                    raise exception 'account_inactive: A conta não está ativa.';
                end if;
                if v_user.email_verified_at is null then
                    raise exception 'email_not_verified: A conta ainda não confirmou o e-mail.';
                end if;

                select m.tenant_id into v_tenant from core.tenant_memberships m where m.user_id = p_user_id and m.role = 'owner' limit 1;
                if v_tenant is null then
                    raise exception 'not_found: A conta não tem um espaço próprio.';
                end if;

                if exists (select 1 from evaluation.grants g where g.tenant_id = v_tenant and g.revoked_at is null and p_now < g.ends_at) then
                    raise exception 'already_active: A conta já tem um acesso de avaliação em vigor.';
                end if;
                if exists (select 1 from core.tenant_memberships m where m.tenant_id = v_tenant and {$paid}) then
                    raise exception 'has_subscription: A conta já tem assinatura ativa; não há o que liberar.';
                end if;
                if (select count(*) from evaluation.grants g where g.revoked_at is null and g.starts_at <= p_now and p_now < g.ends_at) >= p_max_active then
                    raise exception 'no_slots: Não há vagas: o limite de acessos simultâneos foi atingido.';
                end if;

                insert into evaluation.grants (tenant_id, user_id, days, starts_at, ends_at, granted_by)
                values (v_tenant, p_user_id, p_days, p_now, p_now + make_interval(days => p_days), p_admin_id)
                returning id into v_id;

                return v_id;
            end
            \$\$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.revoke_evaluation(p_grant_id uuid, p_admin_id uuid, p_reason text, p_now timestamptz)
            returns uuid
            language plpgsql security definer set search_path = pg_catalog, core, evaluation
            as $$
            declare
                v_user uuid;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));

                if not exists (select 1 from core.admin_users a where a.id = p_admin_id and a.status = 'active') then
                    raise exception 'forbidden: Administrador inválido.';
                end if;

                update evaluation.grants g
                   set revoked_at = p_now, revoked_by = p_admin_id, revoke_reason = nullif(trim(p_reason), '')
                 where g.id = p_grant_id and g.revoked_at is null and p_now < g.ends_at
                returning g.user_id into v_user;

                if v_user is null then
                    raise exception 'not_active: Só é possível revogar um acesso em vigor.';
                end if;

                return v_user;
            end
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.evaluation_feedback(p_limit integer, p_offset integer)
            returns table (
                id uuid, grant_id uuid, user_name text, user_email text, version integer, overall smallint, ease smallint,
                features text, difficulties text, suggestions text, comment text, created_at timestamptz, total_count bigint
            )
            language sql stable security definer set search_path = pg_catalog, core, evaluation
            as $$
                select f.id, f.grant_id, u.name::text, u.email::text, f.version, f.overall, f.ease, f.features,
                       f.difficulties, f.suggestions, f.comment, f.created_at, count(*) over ()
                from evaluation.feedback f
                join core.users u on u.id = f.user_id
                order by f.created_at desc, f.version desc, f.id
                limit least(greatest(p_limit, 1), 200) offset greatest(p_offset, 0)
            $$
            SQL);
    }

    /**
     * Exclusão de conta (LGPD): as avaliações são conteúdo pessoal e são
     * apagadas; o registro da concessão (datas e duração) permanece, com a
     * identidade da conta já anonimizada pelo processo de exclusão. É a única
     * forma de apagar avaliações (o runtime não tem DELETE na tabela).
     */
    private function createErasureFunction(): void
    {
        DB::statement(<<<'SQL'
            create or replace function evaluation.erase_tenant_feedback(p_tenant_id uuid)
            returns integer
            language plpgsql security definer set search_path = pg_catalog, evaluation
            as $$
            declare
                v_count integer;
            begin
                delete from evaluation.feedback where tenant_id = p_tenant_id;
                get diagnostics v_count = row_count;
                return v_count;
            end
            $$
            SQL);
    }

    private function grantRuntime(): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        DB::statement("grant usage on schema evaluation to {$role}");
        // Titular: lê a própria concessão; grava avaliações (somente inclusão).
        DB::statement("grant select on evaluation.grants to {$role}");
        DB::statement("grant select, insert on evaluation.feedback to {$role}");

        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to {$role}");
        }
    }
};
