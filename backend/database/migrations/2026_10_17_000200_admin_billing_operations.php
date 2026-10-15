<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sprint 06.1 — operações comerciais do painel.
 *
 * - Histórico da assinatura aceita a origem "admin" (ações da equipe,
 *   sempre auditadas e pela máquina de estados).
 * - Planos geridos pelo painel sem dar à role de runtime escrita direta em
 *   billing.plans: só por funções SECURITY DEFINER com regras fixas —
 *   criar (sempre como rascunho), editar nome/descrição, editar preço apenas
 *   em rascunho sem assinaturas, mudar status. Um gatilho garante que preço,
 *   moeda, periodicidade e código nunca mudem depois de haver assinatura
 *   (sem mudança retroativa; para outro preço cria-se outro plano).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table billing.subscription_events drop constraint subscription_events_source_check');
        DB::statement("alter table billing.subscription_events add constraint subscription_events_source_check check (source in ('system', 'provider', 'user', 'admin'))");

        DB::statement(<<<'SQL'
            create or replace function billing.protect_plans() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Planos não são apagados; use o status "retired".';
                end if;
                if (new.price_amount is distinct from old.price_amount or new.currency is distinct from old.currency
                    or new.billing_interval is distinct from old.billing_interval or new.code is distinct from old.code
                    or new.is_test is distinct from old.is_test)
                   and exists (select 1 from billing.subscriptions where plan_id = old.id) then
                    raise exception 'O plano % já tem assinaturas: preço, moeda, periodicidade e código não mudam. Crie um novo plano.', old.code;
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger plans_protect before update or delete on billing.plans for each row execute function billing.protect_plans()');

        DB::statement(<<<'SQL'
            create or replace function admin.create_plan(p_code text, p_name text, p_description text, p_price numeric, p_currency text, p_interval text, p_is_test boolean)
            returns uuid language plpgsql security definer set search_path = pg_catalog, billing
            as $$
            declare v_id uuid := gen_random_uuid();
            begin
                insert into billing.plans (id, code, name, description, price_amount, currency, billing_interval, status, is_test, created_at, updated_at)
                values (v_id, p_code, p_name, p_description, p_price, p_currency, p_interval, 'draft', p_is_test, now(), now());
                return v_id;
            end
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.update_plan(p_id uuid, p_name text, p_description text, p_price numeric)
            returns void language plpgsql security definer set search_path = pg_catalog, billing
            as $$
            declare v_plan billing.plans%rowtype;
            begin
                select * into v_plan from billing.plans where id = p_id for update;
                if not found then
                    raise exception 'Plano inexistente.';
                end if;
                if p_price is distinct from v_plan.price_amount and v_plan.status <> 'draft' then
                    raise exception 'O preço só muda enquanto o plano é rascunho. Crie um novo plano.';
                end if;
                update billing.plans set name = p_name, description = p_description, price_amount = p_price, updated_at = now() where id = p_id;
            end
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.set_plan_status(p_id uuid, p_status text)
            returns void language plpgsql security definer set search_path = pg_catalog, billing
            as $$
            begin
                update billing.plans set status = p_status, updated_at = now() where id = p_id;
                if not found then
                    raise exception 'Plano inexistente.';
                end if;
            end
            $$
            SQL);

        $role = $this->runtimeRole();
        foreach (['create_plan(text, text, text, numeric, text, text, boolean)', 'update_plan(uuid, text, text, numeric)', 'set_plan_status(uuid, text)'] as $function) {
            DB::statement("revoke all on function admin.{$function} from public");
            DB::statement("grant execute on function admin.{$function} to {$role}");
        }
    }

    public function down(): void
    {
        foreach (['create_plan(text, text, text, numeric, text, text, boolean)', 'update_plan(uuid, text, text, numeric)', 'set_plan_status(uuid, text)'] as $function) {
            DB::statement("drop function if exists admin.{$function}");
        }
        DB::statement('drop trigger if exists plans_protect on billing.plans');
        DB::statement('drop function if exists billing.protect_plans()');
        DB::statement('alter table billing.subscription_events drop constraint subscription_events_source_check');
        DB::statement("alter table billing.subscription_events add constraint subscription_events_source_check check (source in ('system', 'provider', 'user'))");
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
