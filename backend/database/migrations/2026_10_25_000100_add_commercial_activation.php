<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table core.users add column commercial_registration boolean not null default false');
        DB::statement('alter table core.users drop constraint users_status_check');
        DB::statement("alter table core.users add constraint users_status_check check(status in ('active','pending_activation','suspended','deletion_requested','deleted'))");
        DB::statement('alter table sales.checkout_intents add column subscription_id uuid references billing.subscriptions(id) on delete restrict');
        DB::statement('alter table sales.checkout_intents add column first_payment_ref text');
        DB::statement('create unique index checkout_intent_subscription on sales.checkout_intents(subscription_id) where subscription_id is not null');
        DB::statement(<<<'SQL'
            create or replace function billing.bind_commercial_subscription(p_local uuid, p_reference text)
            returns uuid language plpgsql security definer set search_path = pg_catalog, billing, sales as $$
            declare v_tenant uuid;
            begin
                update billing.subscriptions s set provider_subscription_ref = p_reference
                where s.id = p_local and s.provider = 'asaas' and s.provider_subscription_ref is null
                  and s.status = 'pending' and exists(select 1 from sales.checkout_intents i
                    where i.subscription_id = s.id and i.tenant_id = s.tenant_id)
                returning s.tenant_id into v_tenant;
                return v_tenant;
            end $$
            SQL);
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");
        if (! preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role)) {
            throw new RuntimeException('Role inválida.');
        }
        DB::statement('revoke all on function billing.bind_commercial_subscription(uuid,text) from public');
        DB::statement("grant execute on function billing.bind_commercial_subscription(uuid,text) to {$role}");
    }

    public function down(): void
    {
        if (DB::scalar('select count(*) from core.users where commercial_registration') > 0) {
            throw new RuntimeException('Rollback recusado: há cadastros comerciais a preservar.');
        }
        DB::statement('drop function billing.bind_commercial_subscription(uuid,text)');
        DB::statement('alter table sales.checkout_intents drop column subscription_id');
        DB::statement('alter table sales.checkout_intents drop column first_payment_ref');
        DB::statement('alter table core.users drop column commercial_registration');
        DB::statement('alter table core.users drop constraint users_status_check');
        DB::statement("alter table core.users add constraint users_status_check check(status in ('active','suspended','deletion_requested','deleted'))");
    }
};
