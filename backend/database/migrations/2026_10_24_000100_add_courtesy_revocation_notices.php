<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const FUNCTIONS = [
        'admin.request_courtesy_revocation(uuid, uuid, text, text, timestamptz)',
        'admin.courtesy_revocations()',
        'admin.lock_courtesy_revocation(uuid)',
        'admin.complete_courtesy_notice(uuid, boolean, timestamptz)',
        'admin.cancel_courtesy_revocation(uuid, uuid, text, timestamptz)',
        'admin.apply_courtesy_revocations(timestamptz)',
    ];

    public function up(): void
    {
        // Adição sem UPDATE/backfill: concessões e revogações anteriores permanecem intactas.
        DB::statement(<<<'SQL'
            create table evaluation.courtesy_revocations (
                id uuid primary key default gen_random_uuid(),
                tenant_id uuid not null,
                grant_id uuid not null,
                requested_by uuid not null references core.admin_users(id),
                reason text not null check (char_length(trim(reason)) between 3 and 300),
                exception text check (exception in ('fraud', 'abuse', 'security')),
                state text not null check (state in ('pending', 'failed', 'scheduled', 'canceled', 'executed', 'expired')),
                notification_status text not null default 'pending' check (notification_status in ('pending', 'failed', 'sent')),
                notification_attempts integer not null default 0,
                next_attempt_at timestamptz,
                notice_at timestamptz,
                effective_at timestamptz,
                executed_at timestamptz,
                canceled_at timestamptz,
                canceled_by uuid references core.admin_users(id),
                cancel_reason text check (char_length(trim(cancel_reason)) between 3 and 300),
                created_at timestamptz not null,
                foreign key (tenant_id, grant_id) references evaluation.grants(tenant_id, id) on delete restrict,
                check (state <> 'scheduled' or (exception is null and notification_status = 'sent'
                    and notice_at is not null and effective_at is not null and effective_at >= notice_at + interval '168 hours')),
                check (state <> 'executed' or (executed_at is not null and effective_at is not null)),
                check ((notice_at is not null) = (notification_status = 'sent'))
            )
            SQL);
        DB::statement("create unique index courtesy_revocations_open on evaluation.courtesy_revocations(grant_id) where state in ('pending', 'failed', 'scheduled')");
        DB::statement("create index courtesy_revocations_due on evaluation.courtesy_revocations(effective_at) where state = 'scheduled'");
        RowLevelSecurity::enable('evaluation.courtesy_revocations');

        DB::unprepared(<<<'SQL'
            create or replace function admin.request_courtesy_revocation(p_grant uuid, p_admin uuid, p_reason text, p_exception text, p_now timestamptz)
            returns uuid language plpgsql security definer set search_path = pg_catalog, core, evaluation as $$
            declare v_grant record; v_id uuid;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));
                if not exists (select 1 from core.admin_users where id = p_admin and status = 'active' and role in ('owner', 'manager')) then
                    raise exception 'forbidden: Administrador sem permissão.';
                end if;
                if p_exception is not null and p_exception not in ('fraud', 'abuse', 'security') then
                    raise exception 'invalid_exception: Selecione fraude, abuso ou necessidade de segurança.';
                end if;
                if p_reason is null or char_length(trim(p_reason)) not between 3 and 300 then
                    raise exception 'reason_required: Informe a justificativa da revogação.';
                end if;
                select * into v_grant from evaluation.grants where id = p_grant and kind = 'courtesy'
                    and revoked_at is null and starts_at <= p_now and (ends_at is null or p_now < ends_at) for update;
                if not found then raise exception 'not_active: A cortesia não está em vigor.'; end if;
                if exists (select 1 from evaluation.courtesy_revocations where grant_id = p_grant and state in ('pending', 'failed', 'scheduled')) then
                    raise exception 'already_scheduled: Cancele a solicitação existente antes de solicitar outra revogação.';
                end if;
                insert into evaluation.courtesy_revocations
                    (tenant_id, grant_id, requested_by, reason, exception, state, effective_at, executed_at, created_at)
                values (v_grant.tenant_id, p_grant, p_admin, trim(p_reason), p_exception,
                    case when p_exception is null then 'pending' else 'executed' end,
                    case when p_exception is not null then p_now end,
                    case when p_exception is not null then p_now end, p_now) returning id into v_id;
                if p_exception is not null then
                    update evaluation.grants set revoked_at = p_now, revoked_by = p_admin, revoke_reason = trim(p_reason) where id = p_grant;
                end if;
                return v_id;
            end $$;

            create or replace function admin.courtesy_revocations()
            returns setof evaluation.courtesy_revocations language sql stable security definer
            set search_path = pg_catalog, evaluation as $$ select * from evaluation.courtesy_revocations order by created_at desc, id desc $$;

            create or replace function admin.lock_courtesy_revocation(p_id uuid)
            returns setof evaluation.courtesy_revocations language plpgsql security definer
            set search_path = pg_catalog, evaluation as $$
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));
                return query select * from evaluation.courtesy_revocations where id = p_id for update;
            end $$;

            create or replace function admin.complete_courtesy_notice(p_id uuid, p_sent boolean, p_now timestamptz)
            returns void language plpgsql security definer set search_path = pg_catalog, evaluation as $$
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));
                update evaluation.courtesy_revocations set
                    notification_attempts = notification_attempts + 1,
                    notification_status = case when p_sent then 'sent' else 'failed' end,
                    notice_at = case when p_sent then p_now end,
                    effective_at = case when exception is not null then effective_at when p_sent then p_now + interval '168 hours' end,
                    state = case when exception is not null then state when p_sent then 'scheduled' else 'failed' end,
                    next_attempt_at = case when p_sent then null else p_now + interval '5 minutes' end
                where id = p_id and notification_status <> 'sent' and state in ('pending', 'failed', 'executed')
                    and (next_attempt_at is null or next_attempt_at <= p_now) and notification_attempts < 5;
            end $$;

            create or replace function admin.cancel_courtesy_revocation(p_id uuid, p_admin uuid, p_reason text, p_now timestamptz)
            returns uuid language plpgsql security definer set search_path = pg_catalog, core, evaluation as $$
            declare v_grant uuid;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));
                if not exists (select 1 from core.admin_users where id = p_admin and status = 'active' and role in ('owner', 'manager')) then
                    raise exception 'forbidden: Administrador sem permissão.';
                end if;
                if p_reason is null or char_length(trim(p_reason)) not between 3 and 300 then
                    raise exception 'reason_required: Informe a justificativa do cancelamento.';
                end if;
                update evaluation.courtesy_revocations set state = 'canceled', canceled_by = p_admin,
                    canceled_at = p_now, cancel_reason = trim(p_reason)
                where id = p_id and state in ('pending', 'failed', 'scheduled')
                    and (effective_at is null or p_now < effective_at) returning grant_id into v_grant;
                if v_grant is null then raise exception 'not_active: Não é possível cancelar esta revogação.'; end if;
                return v_grant;
            end $$;

            create or replace function admin.apply_courtesy_revocations(p_now timestamptz)
            returns setof evaluation.courtesy_revocations language plpgsql security definer
            set search_path = pg_catalog, evaluation as $$
            declare v_request record; v_grant record;
            begin
                perform pg_advisory_xact_lock(hashtext('evaluation.grants'));
                for v_request in select * from evaluation.courtesy_revocations
                    where state in ('pending', 'failed', 'scheduled') order by id for update loop
                    select * into v_grant from evaluation.grants where id = v_request.grant_id for update;
                    -- Expiração natural não vira revogação e não é estendida pelo aviso.
                    if v_grant.revoked_at is not null or (v_grant.ends_at is not null and
                        v_grant.ends_at <= p_now and (v_request.effective_at is null or v_grant.ends_at <= v_request.effective_at)) then
                        update evaluation.courtesy_revocations set state = 'expired' where id = v_request.id;
                    elsif v_request.state = 'scheduled' and v_request.notification_status = 'sent'
                        and v_request.effective_at <= p_now and v_request.effective_at >= v_request.notice_at + interval '168 hours' then
                        update evaluation.courtesy_revocations set state = 'executed', executed_at = p_now where id = v_request.id;
                        update evaluation.grants set revoked_at = v_request.effective_at,
                            revoked_by = v_request.requested_by, revoke_reason = v_request.reason where id = v_request.grant_id;
                        return query select * from evaluation.courtesy_revocations where id = v_request.id;
                    end if;
                end loop;
            end $$;

            -- Protege também chamadas legadas e a alteração de prazo: não há atalho para retirar acesso.
            create or replace function evaluation.guard_courtesy_revocation()
            returns trigger language plpgsql security definer set search_path = pg_catalog, evaluation as $$
            begin
                if old.kind = 'courtesy' then
                    if new.ends_at is distinct from old.ends_at and exists (select 1 from evaluation.courtesy_revocations
                        where grant_id = old.id and state in ('pending', 'failed', 'scheduled')) then
                        raise exception 'already_scheduled: Cancele a solicitação de revogação antes de alterar o prazo.';
                    end if;
                    if new.ends_at is not null and (old.ends_at is null or new.ends_at < old.ends_at) then
                        raise exception 'notice_required: Para antecipar o encerramento, use a revogação com aviso prévio.';
                    end if;
                    if old.revoked_at is null and new.revoked_at is not null and not exists (
                        select 1 from evaluation.courtesy_revocations r where r.grant_id = old.id
                          and r.state = 'executed' and r.effective_at = new.revoked_at and r.requested_by = new.revoked_by
                          and (r.exception in ('fraud', 'abuse', 'security') or (r.notification_status = 'sent'
                            and r.notice_at is not null and r.effective_at >= r.notice_at + interval '168 hours'))
                    ) then raise exception 'notice_required: A cortesia exige aviso prévio ou uma exceção justificada.'; end if;
                end if;
                return new;
            end $$;
            revoke all on function evaluation.guard_courtesy_revocation() from public;
            create trigger guard_courtesy_revocation before update on evaluation.grants
                for each row execute function evaluation.guard_courtesy_revocation();
            SQL);

        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException('Role de runtime inválida.');
        }
        DB::statement("revoke all on evaluation.courtesy_revocations from {$role}");
        DB::statement("grant select on evaluation.courtesy_revocations to {$role}");
        foreach (self::FUNCTIONS as $function) {
            DB::statement("revoke all on function {$function} from public");
            DB::statement("grant execute on function {$function} to {$role}");
        }
    }

    public function down(): void
    {
        if (DB::scalar('select count(*) from evaluation.courtesy_revocations') > 0) {
            throw new RuntimeException('Há avisos de revogação registrados: rollback recusado para preservar o histórico.');
        }
        DB::statement('drop trigger guard_courtesy_revocation on evaluation.grants');
        DB::statement('drop function evaluation.guard_courtesy_revocation()');
        foreach (self::FUNCTIONS as $function) {
            DB::statement("drop function {$function}");
        }
        DB::statement('drop table evaluation.courtesy_revocations');
    }
};
