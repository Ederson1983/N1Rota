<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sprint 06.1 — leitura do painel para Clientes e Assinaturas.
 *
 * Funções SECURITY DEFINER que devolvem somente dados cadastrais e
 * comerciais (identificação, assinatura, origem da contratação, pedidos de
 * privacidade sem o conteúdo). Nenhuma toca as tabelas financeiras dos
 * motoristas; o RLS das tabelas de tenant permanece intacto.
 */
return new class extends Migration
{
    private const FUNCTIONS = [
        'admin.list_customers(text, text, text, text, text, integer, integer, uuid)',
        'admin.list_subscriptions(text, text, boolean, text, integer, integer, uuid)',
        'admin.account_privacy_requests(uuid)',
        'admin.subscription_customers()',
    ];

    public function up(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin.list_customers(
                p_search text, p_user_status text, p_subscription_status text, p_origin text, p_plan_code text,
                p_limit integer, p_offset integer, p_user_id uuid default null
            )
            returns table (
                user_id uuid, name text, email text, user_status text, email_verified boolean, created_at timestamptz,
                tenant_id uuid, subscription_id uuid, subscription_status text, plan_code text, plan_name text,
                price_amount numeric, billing_interval text, current_period_end timestamptz, cancel_at timestamptz,
                is_simulated boolean, origin text, utm_source text, open_privacy_requests integer,
                deletion_requested boolean, total_count bigint
            )
            language sql stable security definer set search_path = pg_catalog, core, billing, sales
            as $$
                with base as (
                    select u.id, u.name::text, u.email::text, u.status::text, u.email_verified_at is not null, u.created_at,
                           m.tenant_id, s.id as sid, coalesce(s.status::text, 'none') as sub_status, p.code::text as pcode,
                           p.name::text as pname, coalesce(s.price_amount, p.price_amount), coalesce(s.billing_interval, p.billing_interval)::text,
                           s.current_period_end, s.cancel_at, s.is_simulated,
                           case when i.id is null then 'app' else 'site' end as origin,
                           nullif(i.attribution ->> 'utm_source', '')::text,
                           (select count(*)::integer from core.privacy_requests r
                             where r.user_id = u.id and r.status in ('pending_confirmation', 'confirmed', 'received')),
                           u.status in ('deletion_requested', 'deleted')
                    from core.users u
                    left join core.tenant_memberships m on m.user_id = u.id and m.role = 'owner'
                    left join lateral (
                        select * from billing.subscriptions s
                        where s.tenant_id = m.tenant_id
                        order by (s.status in ('canceled', 'expired')), s.created_at desc
                        limit 1
                    ) s on true
                    left join billing.plans p on p.id = s.plan_id
                    left join lateral (
                        select ci.id, ci.attribution from sales.checkout_intents ci
                        where ci.tenant_id = m.tenant_id and ci.status in ('paid', 'activated')
                        order by ci.created_at limit 1
                    ) i on true
                    where (p_user_id is null or u.id = p_user_id)
                      and (p_search is null or u.name ilike p_search or u.email ilike p_search)
                      and (p_user_status is null or u.status = p_user_status)
                      and (p_subscription_status is null or coalesce(s.status, 'none') = p_subscription_status)
                      and (p_plan_code is null or p.code = p_plan_code)
                      and (p_origin is null or (case when i.id is null then 'app' else 'site' end) = p_origin)
                )
                select base.*, count(*) over () from base
                order by base.created_at desc, base.id
                limit least(greatest(p_limit, 1), 100) offset greatest(p_offset, 0)
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.list_subscriptions(
                p_status text, p_plan_code text, p_simulated boolean, p_search text, p_limit integer, p_offset integer,
                p_subscription_id uuid default null
            )
            returns table (
                id uuid, tenant_id uuid, user_id uuid, customer_name text, customer_email text, plan_id uuid, plan_code text,
                plan_name text, status text, provider text, is_simulated boolean, provider_subscription_ref text,
                price_amount numeric, currency text, billing_interval text, current_period_start timestamptz,
                current_period_end timestamptz, cancel_requested_at timestamptz, cancel_at timestamptz, cancel_source text,
                canceled_at timestamptz, created_at timestamptz, last_payment_status text, last_payment_at timestamptz,
                pending_payments integer, total_count bigint
            )
            language sql stable security definer set search_path = pg_catalog, core, billing
            as $$
                with base as (
                    select s.id, s.tenant_id, u.id as uid, u.name::text, u.email::text, s.plan_id, p.code::text, p.name::text,
                           s.status::text, s.provider::text, s.is_simulated, s.provider_subscription_ref::text,
                           coalesce(s.price_amount, p.price_amount), coalesce(s.currency, p.currency)::text,
                           coalesce(s.billing_interval, p.billing_interval)::text, s.current_period_start, s.current_period_end,
                           s.cancel_requested_at, s.cancel_at, s.cancel_source::text, s.canceled_at, s.created_at,
                           lp.status::text, lp.occurred_at,
                           (select count(*)::integer from billing.payment_transactions t where t.subscription_id = s.id and t.status = 'pending')
                    from billing.subscriptions s
                    join billing.plans p on p.id = s.plan_id
                    left join core.tenant_memberships m on m.tenant_id = s.tenant_id and m.role = 'owner'
                    left join core.users u on u.id = m.user_id
                    left join lateral (
                        select t.status, t.occurred_at from billing.payment_transactions t
                        where t.subscription_id = s.id order by t.occurred_at desc limit 1
                    ) lp on true
                    where (p_subscription_id is null or s.id = p_subscription_id)
                      and (p_status is null or s.status = p_status)
                      and (p_plan_code is null or p.code = p_plan_code)
                      and (p_simulated is null or s.is_simulated = p_simulated)
                      and (p_search is null or u.name ilike p_search or u.email ilike p_search)
                )
                select base.*, count(*) over () from base
                order by base.created_at desc, base.id
                limit least(greatest(p_limit, 1), 100) offset greatest(p_offset, 0)
            $$
            SQL);

        // Assinatura → cliente e plano (junções dos relatórios; sem paginação).
        DB::statement(<<<'SQL'
            create or replace function admin.subscription_customers()
            returns table (subscription_id uuid, tenant_id uuid, plan_code text, plan_name text, customer_name text,
                           customer_email text, site_origin boolean)
            language sql stable security definer set search_path = pg_catalog, core, billing, sales
            as $$
                select s.id, s.tenant_id, p.code::text, p.name::text, u.name::text, u.email::text,
                       exists (select 1 from sales.checkout_intents ci where ci.tenant_id = s.tenant_id and ci.status in ('paid', 'activated'))
                from billing.subscriptions s
                join billing.plans p on p.id = s.plan_id
                left join core.tenant_memberships m on m.tenant_id = s.tenant_id and m.role = 'owner'
                left join core.users u on u.id = m.user_id
            $$
            SQL);

        // Pedidos de privacidade sem token, IP ou conteúdo exportado.
        DB::statement(<<<'SQL'
            create or replace function admin.account_privacy_requests(p_user_id uuid)
            returns table (id uuid, type text, status text, created_at timestamptz, confirmed_at timestamptz,
                           scheduled_for timestamptz, completed_at timestamptz, note text)
            language sql stable security definer set search_path = pg_catalog, core
            as $$
                select id, type::text, status::text, created_at, confirmed_at, scheduled_for, completed_at, note::text
                from core.privacy_requests where user_id = p_user_id order by created_at desc limit 50
            $$
            SQL);

        $role = $this->runtimeRole();
        // Privilégios padrão do schema não valem para estas tabelas: observações e
        // documentos aceitos são somente inclusão; nada é apagado pelo runtime.
        DB::statement("revoke update, delete, truncate on core.admin_notes from {$role}");
        DB::statement("revoke delete, truncate on legal.documents from {$role}");
        DB::statement("revoke update, delete, truncate on legal.acceptances from {$role}");

        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to {$role}");
        }
    }

    public function down(): void
    {
        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function if exists {$function}");
        }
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
