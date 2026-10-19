<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Licença gratuita (cortesia) no Programa de Avaliação existente.
 *
 * evaluation.grants ganha o tipo da concessão:
 * - evaluation: o programa de testes atual (15 ou 30 dias, vagas limitadas),
 *   inalterado;
 * - courtesy: uso completo gratuito concedido pela Nissitech a uma conta, por
 *   6 ou 12 meses ou sem prazo (ends_at nulo), com motivo obrigatório. Não
 *   ocupa vagas da avaliação e não cria nada no provedor de pagamento.
 *
 * Proteção contra cobrança indevida: cortesia só é concedida a conta sem
 * assinatura em aberto (pendente, ativa, em atraso ou suspensa); durante a
 * cortesia a contratação é recusada pela aplicação (StartSubscription).
 * Renovar e alterar o prazo passam por admin.change_courtesy, sob a mesma
 * trava das demais concessões. Contas existentes não recebem nada.
 */
return new class extends Migration
{
    private const NEW_FUNCTIONS = [
        'admin.grant_courtesy(uuid, integer, uuid, text, timestamptz)',
        'admin.change_courtesy(uuid, text, integer, uuid, timestamptz)',
        'admin.license_find_account(text, timestamptz)',
        'admin.license_grants(integer, integer, timestamptz)',
        'admin.license_grant(uuid)',
    ];

    /**
     * Consultas anteriores mantêm a assinatura para compatibilidade. As novas
     * consultas acrescentam o tipo e prazo, sem alterar o retorno das antigas.
     */
    private const LEGACY_FUNCTIONS = [
        'admin.evaluation_find_account(text, timestamptz)',
        'admin.evaluation_grants(integer, integer, timestamptz)',
    ];

    /** Mesma assinatura; corpo passa a tratar concessão sem prazo. */
    private const UPDATED_FUNCTIONS = [
        'admin.evaluation_active_count(timestamptz)',
        'admin.grant_evaluation(uuid, integer, uuid, integer, timestamptz)',
        'admin.revoke_evaluation(uuid, uuid, text, timestamptz)',
    ];

    public function up(): void
    {
        DB::statement("alter table evaluation.grants add column kind text not null default 'evaluation' check (kind in ('evaluation', 'courtesy'))");
        DB::statement('alter table evaluation.grants add column months smallint');
        DB::statement('alter table evaluation.grants add column grant_reason text check (char_length(grant_reason) <= 300)');
        DB::statement('alter table evaluation.grants alter column days drop not null');
        DB::statement('alter table evaluation.grants alter column ends_at drop not null');
        DB::statement('alter table evaluation.grants drop constraint grants_days_check');
        DB::statement(<<<'SQL'
            alter table evaluation.grants add constraint grants_kind_terms_check check (
                (kind = 'evaluation' and days is not null and days in (15, 30) and months is null and ends_at is not null)
                or (kind = 'courtesy' and days is null and nullif(trim(grant_reason), '') is not null
                    and char_length(trim(grant_reason)) >= 3
                    and ((months is not null and months in (6, 12) and ends_at is not null) or (months is null and ends_at is null)))
            )
            SQL);

        $this->createFunctions();
        $this->createLegacyQueries();
        $this->grantRuntime([...self::NEW_FUNCTIONS, ...self::UPDATED_FUNCTIONS, ...self::LEGACY_FUNCTIONS]);
    }

    public function down(): void
    {
        if (DB::scalar("select count(*) from evaluation.grants where kind = 'courtesy'") > 0) {
            throw new RuntimeException('Há licenças gratuitas registradas: rollback recusado para não perder dados.');
        }

        foreach (self::NEW_FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }

        DB::statement('alter table evaluation.grants drop constraint grants_kind_terms_check');
        DB::statement('alter table evaluation.grants alter column ends_at set not null');
        DB::statement('alter table evaluation.grants alter column days set not null');
        DB::statement('alter table evaluation.grants add constraint grants_days_check check (days in (15, 30))');
        DB::statement('alter table evaluation.grants drop column grant_reason');
        DB::statement('alter table evaluation.grants drop column months');
        DB::statement('alter table evaluation.grants drop column kind');

        // Funções do programa original, exatamente como na migration que as criou.
        $original = require __DIR__.'/2026_10_19_000100_create_evaluation_program.php';
        (fn () => $this->createFunctions())->call($original);
        (fn () => $this->grantRuntime())->call($original);
    }

    private function createFunctions(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin.license_grant(p_grant_id uuid)
            returns table (user_id uuid, kind text)
            language sql stable security definer set search_path = pg_catalog, evaluation
            as $$
                select g.user_id, g.kind from evaluation.grants g where g.id = p_grant_id
            $$
            SQL);

        // Estado de uma concessão em um instante; sem prazo (ends_at nulo) = em vigor até revogar.
        $status = "case when g.revoked_at is not null then 'revoked' when p_now < g.starts_at then 'pending' when g.ends_at is null or p_now < g.ends_at then 'active' else 'expired' end";
        $inForce = 'g.revoked_at is null and (g.ends_at is null or p_now < g.ends_at)';
        // Assinatura que já dá acesso completo (programa de avaliação, regra original).
        $paid = "exists (select 1 from billing.subscriptions s where s.tenant_id = m.tenant_id and s.status = 'active'
                   and (s.current_period_end is null or p_now < s.current_period_end)
                   and (s.cancel_at is null or p_now < s.cancel_at))";

        DB::statement(<<<SQL
            create or replace function admin.license_find_account(p_email text, p_now timestamptz)
            returns table (
                user_id uuid, name text, email text, user_status text, email_verified boolean, created_at timestamptz,
                tenant_id uuid, subscription_status text, has_paid_access boolean,
                current_grant_id uuid, current_grant_status text, current_grant_ends_at timestamptz, grants_count integer,
                current_grant_kind text, has_open_subscription boolean
            )
            language sql stable security definer set search_path = pg_catalog, core, billing, evaluation
            as \$\$
                select u.id, u.name::text, u.email::text, u.status::text, u.email_verified_at is not null, u.created_at,
                       m.tenant_id,
                       (select s.status::text from billing.subscriptions s where s.tenant_id = m.tenant_id
                         order by (s.status in ('canceled', 'expired')), s.created_at desc limit 1),
                       {$paid},
                       cg.id, cg.status, cg.ends_at,
                       (select count(*)::integer from evaluation.grants x where x.tenant_id = m.tenant_id),
                       cg.kind,
                       exists (select 1 from billing.subscriptions s where s.tenant_id = m.tenant_id
                                and s.status in ('pending', 'active', 'past_due', 'suspended'))
                from core.users u
                left join core.tenant_memberships m on m.user_id = u.id and m.role = 'owner'
                left join lateral (
                    select g.id, {$status} as status, g.ends_at, g.kind from evaluation.grants g
                    where g.tenant_id = m.tenant_id
                    order by g.created_at desc, (g.revoked_at is null) desc, g.starts_at desc, g.id desc limit 1
                ) cg on true
                where u.email = lower(trim(p_email))
            \$\$
            SQL);

        DB::statement(<<<SQL
            create or replace function admin.license_grants(p_limit integer, p_offset integer, p_now timestamptz)
            returns table (
                id uuid, user_id uuid, user_name text, user_email text, days smallint, status text,
                starts_at timestamptz, ends_at timestamptz, granted_by_name text, revoked_at timestamptz,
                revoked_by_name text, revoke_reason text, created_at timestamptz, feedback_versions integer, total_count bigint,
                kind text, months smallint, grant_reason text
            )
            language sql stable security definer set search_path = pg_catalog, core, evaluation
            as \$\$
                select g.id, g.user_id, u.name::text, u.email::text, g.days, {$status}, g.starts_at, g.ends_at,
                       ga.name::text, g.revoked_at, gr.name::text, g.revoke_reason, g.created_at,
                       (select count(*)::integer from evaluation.feedback f where f.grant_id = g.id),
                       count(*) over (), g.kind, g.months, g.grant_reason
                from evaluation.grants g
                join core.users u on u.id = g.user_id
                join core.admin_users ga on ga.id = g.granted_by
                left join core.admin_users gr on gr.id = g.revoked_by
                order by g.created_at desc, g.id
                limit least(greatest(p_limit, 1), 100) offset greatest(p_offset, 0)
            \$\$
            SQL);

        // Vagas: só o programa de avaliação (cortesias não ocupam vaga).
        DB::statement(<<<'SQL'
            create or replace function admin.evaluation_active_count(p_now timestamptz)
            returns integer
            language sql stable security definer set search_path = pg_catalog, evaluation
            as $$
                select count(*)::integer from evaluation.grants g
                where g.kind = 'evaluation' and g.revoked_at is null and g.starts_at <= p_now and p_now < g.ends_at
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
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));

                if p_days is null or p_days not in (15, 30) then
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

                if exists (select 1 from evaluation.grants g where g.tenant_id = v_tenant and {$inForce}) then
                    raise exception 'already_active: A conta já tem um acesso de avaliação ou licença gratuita em vigor.';
                end if;
                if exists (select 1 from core.tenant_memberships m where m.tenant_id = v_tenant and {$paid}) then
                    raise exception 'has_subscription: A conta já tem assinatura ativa; não há o que liberar.';
                end if;
                if (select count(*) from evaluation.grants g where g.kind = 'evaluation' and g.revoked_at is null and g.starts_at <= p_now and p_now < g.ends_at) >= p_max_active then
                    raise exception 'no_slots: Não há vagas: o limite de acessos simultâneos foi atingido.';
                end if;

                insert into evaluation.grants (tenant_id, user_id, days, starts_at, ends_at, granted_by)
                values (v_tenant, p_user_id, p_days, p_now, p_now + make_interval(days => p_days), p_admin_id)
                returning id into v_id;

                return v_id;
            end
            \$\$
            SQL);

        DB::statement(<<<SQL
            create or replace function admin.revoke_evaluation(p_grant_id uuid, p_admin_id uuid, p_reason text, p_now timestamptz)
            returns uuid
            language plpgsql security definer set search_path = pg_catalog, core, evaluation
            as \$\$
            declare
                v_user uuid;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));

                if not exists (select 1 from core.admin_users a where a.id = p_admin_id and a.status = 'active') then
                    raise exception 'forbidden: Administrador inválido.';
                end if;

                update evaluation.grants g
                   set revoked_at = p_now, revoked_by = p_admin_id, revoke_reason = nullif(trim(p_reason), '')
                 where g.id = p_grant_id and {$inForce}
                returning g.user_id into v_user;

                if v_user is null then
                    raise exception 'not_active: Só é possível revogar um acesso em vigor.';
                end if;

                return v_user;
            end
            \$\$
            SQL);

        // Cortesia: p_months 6 ou 12; nulo = sem prazo determinado.
        DB::statement(<<<SQL
            create or replace function admin.grant_courtesy(p_user_id uuid, p_months integer, p_admin_id uuid, p_reason text, p_now timestamptz)
            returns uuid
            language plpgsql security definer set search_path = pg_catalog, core, billing, evaluation
            as \$\$
            declare
                v_user record;
                v_tenant uuid;
                v_id uuid;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));

                if p_months is not null and p_months not in (6, 12) then
                    raise exception 'invalid_term: O prazo deve ser de 6 ou 12 meses, ou sem prazo determinado.';
                end if;
                if nullif(trim(p_reason), '') is null or char_length(trim(p_reason)) not between 3 and 300 then
                    raise exception 'reason_required: Informe o motivo da licença gratuita.';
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

                if exists (select 1 from evaluation.grants g where g.tenant_id = v_tenant and {$inForce}) then
                    raise exception 'already_active: A conta já tem um acesso de avaliação ou licença gratuita em vigor. Revogue-o antes ou altere o prazo.';
                end if;
                -- Nada de cortesia sobre assinatura em aberto: evita pagar e ter cortesia ao mesmo tempo.
                if exists (select 1 from billing.subscriptions s where s.tenant_id = v_tenant and s.status in ('pending', 'active', 'past_due', 'suspended')) then
                    raise exception 'has_subscription: A conta tem assinatura em aberto. O titular precisa cancelá-la antes da licença gratuita, para não haver cobrança.';
                end if;

                insert into evaluation.grants (tenant_id, user_id, kind, months, grant_reason, starts_at, ends_at, granted_by)
                values (v_tenant, p_user_id, 'courtesy', p_months, trim(p_reason), p_now,
                        case when p_months is null then null else p_now + make_interval(months => p_months) end, p_admin_id)
                returning id into v_id;

                return v_id;
            end
            \$\$
            SQL);

        // Renovar: soma o prazo ao fim atual. Alterar: novo prazo contado do início. Nulo = sem prazo.
        DB::statement(<<<SQL
            create or replace function admin.change_courtesy(p_grant_id uuid, p_mode text, p_months integer, p_admin_id uuid, p_now timestamptz)
            returns table (user_id uuid, previous_ends_at timestamptz, ends_at timestamptz)
            language plpgsql security definer set search_path = pg_catalog, core, evaluation
            as \$\$
            declare
                v_grant record;
                v_end timestamptz;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));

                if p_mode is null or p_mode not in ('renew', 'change') then
                    raise exception 'invalid_term: Operação inválida.';
                end if;
                if p_months is not null and p_months not in (6, 12) then
                    raise exception 'invalid_term: O prazo deve ser de 6 ou 12 meses, ou sem prazo determinado.';
                end if;
                if not exists (select 1 from core.admin_users a where a.id = p_admin_id and a.status = 'active') then
                    raise exception 'forbidden: Administrador inválido.';
                end if;

                select g.* into v_grant from evaluation.grants g where g.id = p_grant_id and g.kind = 'courtesy' and {$inForce};
                if not found then
                    raise exception 'not_active: Só é possível renovar ou alterar uma licença gratuita em vigor.';
                end if;
                if p_mode = 'renew' and v_grant.ends_at is null then
                    raise exception 'invalid_term: A licença já não tem prazo determinado.';
                end if;

                v_end := case
                    when p_months is null then null
                    when p_mode = 'renew' then v_grant.ends_at + make_interval(months => p_months)
                    else v_grant.starts_at + make_interval(months => p_months)
                end;
                if v_end is not null and v_end <= p_now then
                    raise exception 'invalid_term: O novo prazo já teria terminado. Para encerrar agora, revogue a licença.';
                end if;

                update evaluation.grants g set ends_at = v_end, months = p_months where g.id = p_grant_id;

                return query select v_grant.user_id, v_grant.ends_at, v_end;
            end
            \$\$
            SQL);
    }

    /** Contratos SQL anteriores: mesmas colunas, delegando às consultas ampliadas. */
    private function createLegacyQueries(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin.evaluation_find_account(p_email text, p_now timestamptz)
            returns table (
                user_id uuid, name text, email text, user_status text, email_verified boolean, created_at timestamptz,
                tenant_id uuid, subscription_status text, has_paid_access boolean,
                current_grant_id uuid, current_grant_status text, current_grant_ends_at timestamptz, grants_count integer
            )
            language sql stable security definer set search_path = pg_catalog, admin
            as $$
                select user_id, name, email, user_status, email_verified, created_at, tenant_id,
                       subscription_status, has_paid_access, current_grant_id, current_grant_status,
                       current_grant_ends_at, grants_count
                  from admin.license_find_account(p_email, p_now)
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.evaluation_grants(p_limit integer, p_offset integer, p_now timestamptz)
            returns table (
                id uuid, user_id uuid, user_name text, user_email text, days smallint, status text,
                starts_at timestamptz, ends_at timestamptz, granted_by_name text, revoked_at timestamptz,
                revoked_by_name text, revoke_reason text, created_at timestamptz, feedback_versions integer, total_count bigint
            )
            language sql stable security definer set search_path = pg_catalog, admin
            as $$
                select id, user_id, user_name, user_email, days, status, starts_at, ends_at,
                       granted_by_name, revoked_at, revoked_by_name, revoke_reason, created_at,
                       feedback_versions, total_count
                  from admin.license_grants(p_limit, p_offset, p_now)
            $$
            SQL);
    }

    /** @param  list<string>  $functions */
    private function grantRuntime(array $functions): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        foreach ($functions as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to {$role}");
        }
    }
};
