<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 05: painel administrativo Nissitech, trilha de auditoria,
 * solicitações de privacidade (LGPD) e revisão de privilégios do core.
 *
 * O painel não lê tabelas de tenant diretamente (RLS forçado): usa funções
 * SECURITY DEFINER do schema admin, que devolvem somente dados comerciais
 * (conta, assinatura, indicadores), nunca registros financeiros.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Novos estados do titular: exclusão solicitada e conta excluída (anonimizada).
        DB::statement('alter table core.users drop constraint users_status_check');
        DB::statement("alter table core.users add constraint users_status_check check (status in ('active', 'suspended', 'deletion_requested', 'deleted'))");

        Schema::create('core.admin_users', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name', 120);
            $table->string('email', 254)->unique();
            $table->string('password');
            $table->string('role', 20);
            $table->string('status', 20)->default('active');
            $table->rememberToken();
            $table->timestampTz('last_login_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("alter table core.admin_users add constraint admin_users_role_check check (role in ('viewer', 'manager'))");
        DB::statement("alter table core.admin_users add constraint admin_users_status_check check (status in ('active', 'disabled'))");
        DB::statement('alter table core.admin_users add constraint admin_users_email_lowercase_check check (email = lower(email))');

        Schema::create('core.admin_audit_log', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('admin_user_id')->nullable()->constrained('core.admin_users')->restrictOnDelete();
            $table->string('action', 60);
            $table->string('target_type', 40)->nullable();
            $table->uuid('target_id')->nullable();
            $table->jsonb('details')->default('{}');
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['created_at']);
            $table->index(['target_type', 'target_id']);
        });

        Schema::create('core.privacy_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('core.users')->restrictOnDelete();
            $table->uuid('tenant_id')->nullable();
            $table->string('type', 20);
            $table->string('status', 24);
            $table->string('token_hash', 64)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('scheduled_for')->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'type', 'status']);
            $table->unique(['token_hash']);
        });
        DB::statement("alter table core.privacy_requests add constraint privacy_requests_type_check check (type in ('export', 'deletion'))");
        DB::statement("alter table core.privacy_requests add constraint privacy_requests_status_check check (status in ('pending_confirmation', 'confirmed', 'completed', 'canceled', 'expired'))");

        $this->createAdminReadModel();
        $this->grantRuntime();
    }

    public function down(): void
    {
        DB::statement('drop schema if exists admin cascade');
        Schema::dropIfExists('core.privacy_requests');
        Schema::dropIfExists('core.admin_audit_log');
        Schema::dropIfExists('core.admin_users');
        DB::statement('alter table core.users drop constraint users_status_check');
        DB::statement("alter table core.users add constraint users_status_check check (status in ('active', 'suspended'))");
    }

    private function createAdminReadModel(): void
    {
        DB::statement('create schema if not exists admin');

        DB::statement(<<<'SQL'
            create or replace function admin.list_accounts(
                p_search text, p_user_status text, p_subscription_status text, p_limit integer, p_offset integer,
                p_user_id uuid default null
            )
            returns table (
                user_id uuid, name text, email text, user_status text, email_verified boolean,
                created_at timestamptz, tenant_id uuid, subscription_status text, plan_code text,
                current_period_end timestamptz, is_simulated boolean, total_count bigint
            )
            language sql stable security definer set search_path = pg_catalog, core, billing
            as $$
                with base as (
                    select u.id, u.name::text, u.email::text, u.status::text, u.email_verified_at is not null,
                           u.created_at, m.tenant_id, coalesce(s.status::text, 'none') as sub_status,
                           p.code::text, s.current_period_end, s.is_simulated
                    from core.users u
                    left join core.tenant_memberships m on m.user_id = u.id and m.role = 'owner'
                    left join lateral (
                        select * from billing.subscriptions s
                        where s.tenant_id = m.tenant_id
                        order by (s.status in ('canceled', 'expired')), s.created_at desc
                        limit 1
                    ) s on true
                    left join billing.plans p on p.id = s.plan_id
                    where (p_user_id is null or u.id = p_user_id)
                      and (p_search is null or u.name ilike p_search or u.email ilike p_search)
                      and (p_user_status is null or u.status = p_user_status)
                      and (p_subscription_status is null or coalesce(s.status, 'none') = p_subscription_status)
                )
                select base.*, count(*) over () from base
                order by base.created_at desc, base.id
                limit least(greatest(p_limit, 1), 100) offset greatest(p_offset, 0)
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.subscription_history(p_tenant uuid)
            returns table (
                kind text, occurred_at timestamptz, from_status text, to_status text, source text,
                plan_code text, amount numeric, currency text, payment_status text, is_simulated boolean
            )
            language sql stable security definer set search_path = pg_catalog, billing
            as $$
                select 'transition', e.occurred_at, e.from_status::text, e.to_status::text, e.source::text,
                       p.code::text, null::numeric, null::text, null::text, s.is_simulated
                from billing.subscription_events e
                join billing.subscriptions s on s.id = e.subscription_id
                join billing.plans p on p.id = s.plan_id
                where e.tenant_id = p_tenant
                union all
                select 'payment', t.occurred_at, null, null, 'provider', p.code::text,
                       t.amount, t.currency::text, t.status::text, t.is_simulated
                from billing.payment_transactions t
                join billing.subscriptions s on s.id = t.subscription_id
                join billing.plans p on p.id = s.plan_id
                where t.tenant_id = p_tenant
                order by 2 desc
                limit 200
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.billing_indicators(p_since timestamptz)
            returns jsonb
            language sql stable security definer set search_path = pg_catalog, core, billing
            as $$
                select jsonb_build_object(
                    'accounts', (select count(*) from core.users where status <> 'deleted'),
                    'accounts_by_status', (select coalesce(jsonb_object_agg(status, total), '{}') from (
                        select status, count(*) total from core.users group by status) x),
                    'subscriptions_by_status', (select coalesce(jsonb_object_agg(status, total), '{}') from (
                        select status, count(*) total from billing.subscriptions where not is_simulated group by status) x),
                    'simulated_subscriptions', (select count(*) from billing.subscriptions where is_simulated),
                    'payments_since', (select jsonb_build_object(
                        'succeeded_count', count(*) filter (where status = 'succeeded'),
                        'succeeded_amount', coalesce(sum(amount) filter (where status = 'succeeded'), 0),
                        'failed_count', count(*) filter (where status = 'failed'),
                        'refunded_count', count(*) filter (where status = 'refunded'))
                        from billing.payment_transactions where not is_simulated and occurred_at >= p_since),
                    'simulated_payments_since', (select count(*) from billing.payment_transactions
                        where is_simulated and occurred_at >= p_since)
                )
            $$
            SQL);

        foreach (['admin.list_accounts(text, text, text, integer, integer, uuid)', 'admin.subscription_history(uuid)', 'admin.billing_indicators(timestamptz)'] as $function) {
            DB::statement("revoke all on function {$function} from public");
        }
    }

    private function grantRuntime(): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        DB::statement("grant usage on schema admin to {$role}");
        DB::statement("grant execute on function admin.list_accounts(text, text, text, integer, integer, uuid), admin.subscription_history(uuid), admin.billing_indicators(timestamptz) to {$role}");

        // Revisão do core: o runtime anonimiza, mas nunca apaga identidades, tenants ou vínculos.
        DB::statement("revoke delete, truncate on core.users, core.tenants, core.tenant_memberships from {$role}");
        DB::statement("grant select, insert, update on core.admin_users to {$role}");
        DB::statement("revoke delete, truncate on core.admin_users from {$role}");
        // Auditoria administrativa: somente inclusão e leitura.
        DB::statement("revoke all on core.admin_audit_log from {$role}");
        DB::statement("grant select, insert on core.admin_audit_log to {$role}");
        DB::statement("revoke all on core.privacy_requests from {$role}");
        DB::statement("grant select, insert, update on core.privacy_requests to {$role}");
    }
};
