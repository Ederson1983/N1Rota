<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 06.1 — gestão comercial no painel Nissitech (ADR-0011).
 *
 * - Papel "owner" no painel (planos e documentos legais).
 * - Preço contratado registrado na assinatura: mudar o catálogo não altera
 *   o que já foi contratado.
 * - Cancelamento agendado (solicitado × efetivo).
 * - Valor mensal normalizado em cada transição (base de MRR e churn).
 * - Observações comerciais da equipe (somente inclusão).
 * - Documentos legais versionados e aceites imutáveis.
 * - Pedido de cópia dos dados pelo titular (atendido sem expor o conteúdo).
 * - Funções de leitura do painel (SECURITY DEFINER): leem só dados
 *   comerciais do billing, sem afrouxar o RLS das tabelas dos motoristas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table core.admin_users drop constraint admin_users_role_check');
        DB::statement("alter table core.admin_users add constraint admin_users_role_check check (role in ('viewer', 'manager', 'owner'))");

        $this->subscriptionsContract();
        $this->notes();
        $this->legal();
        $this->privacyAccess();
        $this->readModel();
        $this->grantRuntime();
    }

    public function down(): void
    {
        foreach (['billing_subscriptions()', 'billing_subscription_events()', 'billing_transactions()', 'billing_webhook_events()'] as $function) {
            DB::statement("drop function if exists admin.{$function}");
        }
        Schema::dropIfExists('legal.acceptances');
        Schema::dropIfExists('legal.documents');
        DB::statement('drop function if exists legal.protect_documents() cascade');
        DB::statement('drop schema if exists legal');
        Schema::dropIfExists('core.admin_notes');
        Schema::table('billing.subscription_events', fn (Blueprint $table) => $table->dropColumn('monthly_amount'));
        Schema::table('billing.subscriptions', fn (Blueprint $table) => $table->dropColumn(['price_amount', 'currency', 'billing_interval', 'cancel_requested_at', 'cancel_at', 'cancel_source']));
    }

    private function subscriptionsContract(): void
    {
        Schema::table('billing.subscriptions', function (Blueprint $table): void {
            // Condições contratadas (o catálogo pode mudar depois).
            $table->decimal('price_amount', 12, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->string('billing_interval', 10)->nullable();
            // Cancelamento solicitado (efetivo ao fim da vigência).
            $table->timestampTz('cancel_requested_at')->nullable();
            $table->timestampTz('cancel_at')->nullable();
            $table->string('cancel_source', 20)->nullable();
        });

        DB::statement('alter table billing.subscriptions disable row level security');
        DB::statement(<<<'SQL'
            update billing.subscriptions s set price_amount = p.price_amount, currency = p.currency, billing_interval = p.billing_interval
              from billing.plans p where p.id = s.plan_id and s.price_amount is null
            SQL);
        DB::statement('alter table billing.subscriptions enable row level security');

        Schema::table('billing.subscription_events', function (Blueprint $table): void {
            // Receita recorrente mensal da assinatura após a transição (0 quando não recorrente).
            $table->decimal('monthly_amount', 12, 2)->nullable();
        });

        DB::statement('alter table billing.subscription_events disable row level security');
        DB::statement(<<<'SQL'
            update billing.subscription_events e
               set monthly_amount = case when e.to_status in ('active', 'past_due')
                    then round(case when s.billing_interval = 'year' then s.price_amount / 12 else s.price_amount end, 2) else 0 end
              from billing.subscriptions s where s.id = e.subscription_id and e.monthly_amount is null
            SQL);
        DB::statement('alter table billing.subscription_events enable row level security');
    }

    private function notes(): void
    {
        Schema::create('core.admin_notes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('admin_user_id')->constrained('core.admin_users')->restrictOnDelete();
            $table->string('target_type', 30);
            $table->uuid('target_id');
            $table->string('body', 1000);
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['target_type', 'target_id', 'created_at']);
        });
        DB::statement("alter table core.admin_notes add constraint admin_notes_target_check check (target_type in ('account', 'subscription'))");
    }

    private function legal(): void
    {
        DB::statement('create schema if not exists legal');

        Schema::create('legal.documents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('type', 30);
            $table->unsignedInteger('version');
            $table->string('title', 160);
            $table->text('body');
            // SHA-256 do texto: comprova o conteúdo exato que foi aceito.
            $table->char('body_hash', 64);
            $table->string('status', 12)->default('draft');
            $table->date('effective_from')->nullable();
            $table->foreignUuid('created_by')->nullable()->constrained('core.admin_users')->restrictOnDelete();
            $table->foreignUuid('approved_by')->nullable()->constrained('core.admin_users')->restrictOnDelete();
            $table->timestampTz('approved_at')->nullable();
            $table->string('approval_note', 255)->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('retired_at')->nullable();
            $table->timestampsTz();

            $table->unique(['type', 'version']);
        });
        DB::statement("alter table legal.documents add constraint documents_type_check check (type in ('terms_of_use', 'privacy_policy', 'subscription_contract'))");
        DB::statement("alter table legal.documents add constraint documents_status_check check (status in ('draft', 'approved', 'published', 'retired'))");
        // Uma versão publicada por tipo.
        DB::statement("create unique index documents_one_published_per_type on legal.documents (type) where status = 'published'");

        // Fora de rascunho, o texto é imutável; documento aprovado/publicado nunca é apagado.
        DB::statement(<<<'SQL'
            create or replace function legal.protect_documents() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    if old.status <> 'draft' then
                        raise exception 'Documento legal % v% não pode ser apagado (status %).', old.type, old.version, old.status;
                    end if;
                    return old;
                end if;
                if old.status <> 'draft' and (new.body is distinct from old.body or new.body_hash is distinct from old.body_hash
                    or new.title is distinct from old.title or new.type is distinct from old.type or new.version is distinct from old.version) then
                    raise exception 'Documento legal % v% não pode ser alterado depois de aprovado.', old.type, old.version;
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger documents_protect before update or delete on legal.documents for each row execute function legal.protect_documents()');

        Schema::create('legal.acceptances', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->constrained('legal.documents')->restrictOnDelete();
            $table->char('body_hash', 64);
            $table->foreignUuid('user_id')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('intent_id')->nullable()->constrained('sales.checkout_intents')->nullOnDelete();
            $table->string('context', 30);
            $table->timestampTz('accepted_at')->useCurrent();
            $table->string('ip_hash', 64)->nullable();
            $table->string('user_agent', 255)->nullable();

            $table->index(['user_id', 'accepted_at']);
            $table->index(['intent_id']);
        });
        DB::statement("alter table legal.acceptances add constraint acceptances_context_check check (context in ('checkout', 'signup', 'in_app'))");
    }

    private function privacyAccess(): void
    {
        DB::statement('alter table core.privacy_requests drop constraint privacy_requests_type_check');
        DB::statement("alter table core.privacy_requests add constraint privacy_requests_type_check check (type in ('export', 'deletion', 'access'))");
        DB::statement('alter table core.privacy_requests drop constraint privacy_requests_status_check');
        DB::statement("alter table core.privacy_requests add constraint privacy_requests_status_check check (status in ('pending_confirmation', 'confirmed', 'completed', 'canceled', 'expired', 'received', 'ready'))");
    }

    /**
     * Leituras do painel sobre o billing de todos os tenants. Devolvem só
     * colunas comerciais (nunca o payload bruto dos webhooks nem dados
     * financeiros dos motoristas). Escritas continuam sob o RLS do tenant.
     */
    private function readModel(): void
    {
        DB::statement(<<<'SQL'
            create or replace function admin.billing_subscriptions()
            returns table (
                id uuid, tenant_id uuid, plan_id uuid, status text, provider text, is_simulated boolean,
                provider_subscription_ref text, current_period_start timestamptz, current_period_end timestamptz,
                canceled_at timestamptz, ended_at timestamptz, cancel_requested_at timestamptz, cancel_at timestamptz,
                cancel_source text, price_amount numeric, currency text, billing_interval text,
                created_at timestamptz, updated_at timestamptz
            )
            language sql stable security definer set search_path = pg_catalog, billing
            as $$
                select id, tenant_id, plan_id, status::text, provider::text, is_simulated, provider_subscription_ref::text,
                       current_period_start, current_period_end, canceled_at, ended_at, cancel_requested_at, cancel_at,
                       cancel_source::text, price_amount, currency::text, billing_interval::text, created_at, updated_at
                from billing.subscriptions
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.billing_subscription_events()
            returns table (
                id uuid, tenant_id uuid, subscription_id uuid, from_status text, to_status text, source text,
                reason text, monthly_amount numeric, occurred_at timestamptz
            )
            language sql stable security definer set search_path = pg_catalog, billing
            as $$
                select id, tenant_id, subscription_id, from_status::text, to_status::text, source::text, reason::text,
                       monthly_amount, occurred_at
                from billing.subscription_events
            $$
            SQL);

        DB::statement(<<<'SQL'
            create or replace function admin.billing_transactions()
            returns table (
                id uuid, tenant_id uuid, subscription_id uuid, provider text, is_simulated boolean,
                provider_reference text, amount numeric, currency text, status text, failure_reason text,
                occurred_at timestamptz, created_at timestamptz
            )
            language sql stable security definer set search_path = pg_catalog, billing
            as $$
                select id, tenant_id, subscription_id, provider::text, is_simulated, provider_reference::text, amount,
                       currency::text, status::text, failure_reason::text, occurred_at, created_at
                from billing.payment_transactions
            $$
            SQL);

        // Caixa de webhooks sem o payload bruto (falhas e reconciliação).
        DB::statement(<<<'SQL'
            create or replace function admin.billing_webhook_events()
            returns table (
                id uuid, provider text, external_event_id text, event_type text, processing_status text,
                processing_note text, subscription_id uuid, received_at timestamptz, processed_at timestamptz
            )
            language sql stable security definer set search_path = pg_catalog, billing
            as $$
                select id, provider::text, external_event_id::text, event_type::text, processing_status::text,
                       processing_note::text, subscription_id, received_at, processed_at
                from billing.payment_events
            $$
            SQL);

        foreach (['billing_subscriptions()', 'billing_subscription_events()', 'billing_transactions()', 'billing_webhook_events()'] as $function) {
            DB::statement("revoke all on function admin.{$function} from public");
        }
    }

    private function grantRuntime(): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        DB::statement("grant execute on function admin.billing_subscriptions(), admin.billing_subscription_events(), admin.billing_transactions(), admin.billing_webhook_events() to {$role}");
        // Observações: somente inclusão e leitura.
        DB::statement("grant select, insert on core.admin_notes to {$role}");
        DB::statement("grant usage on schema legal to {$role}");
        DB::statement("grant select, insert, update on legal.documents to {$role}");
        DB::statement("grant select, insert on legal.acceptances to {$role}");
    }
};
