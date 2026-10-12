<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Billing (ADR-0008): planos, assinaturas por tenant, histórico de transições,
 * transações de pagamento e caixa de entrada idempotente de webhooks.
 *
 * Nenhum plano, preço, prazo de tolerância ou política de cancelamento é
 * criado aqui: são decisões comerciais ainda não tomadas.
 */
return new class extends Migration
{
    private const TENANT_TABLES = [
        'billing.subscriptions',
        'billing.subscription_events',
        'billing.payment_transactions',
    ];

    public function up(): void
    {
        DB::statement('create schema if not exists billing');

        Schema::create('billing.plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('code', 40)->unique();
            $table->string('name', 80);
            $table->string('description', 500)->nullable();
            $table->decimal('price_amount', 12, 2);
            $table->char('currency', 3)->default('BRL');
            $table->string('billing_interval', 10);
            $table->string('status', 10)->default('draft');
            $table->timestampsTz();
        });
        DB::statement('alter table billing.plans add constraint plans_price_check check (price_amount >= 0)');
        DB::statement("alter table billing.plans add constraint plans_interval_check check (billing_interval in ('month', 'year'))");
        DB::statement("alter table billing.plans add constraint plans_status_check check (status in ('draft', 'active', 'retired'))");

        Schema::create('billing.subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('core.tenants')->restrictOnDelete();
            $table->foreignUuid('plan_id')->constrained('billing.plans')->restrictOnDelete();
            $table->string('status', 12);
            $table->string('provider', 30);
            $table->boolean('is_simulated');
            $table->string('provider_subscription_ref', 120)->nullable();
            $table->timestampTz('current_period_start')->nullable();
            $table->timestampTz('current_period_end')->nullable();
            $table->timestampTz('canceled_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            // Instante do último evento do provedor aplicado (eventos mais antigos não regridem o estado).
            $table->timestampTz('last_provider_event_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['provider', 'provider_subscription_ref']);
        });
        DB::statement("alter table billing.subscriptions add constraint subscriptions_status_check check (status in ('pending', 'active', 'past_due', 'suspended', 'canceled', 'expired'))");
        DB::statement('alter table billing.subscriptions add constraint subscriptions_period_check check (current_period_end is null or current_period_start is null or current_period_end > current_period_start)');
        // Uma assinatura em aberto por tenant; encerradas ficam no histórico.
        DB::statement("create unique index subscriptions_one_open_per_tenant on billing.subscriptions (tenant_id) where status not in ('canceled', 'expired')");

        Schema::create('billing.payment_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('provider', 30);
            $table->string('external_event_id', 120);
            $table->string('event_type', 60);
            $table->jsonb('payload');
            $table->string('processing_status', 12)->default('received');
            $table->string('processing_note', 255)->nullable();
            $table->uuid('subscription_id')->nullable();
            $table->timestampTz('received_at')->useCurrent();
            $table->timestampTz('processed_at')->nullable();

            // Idempotência: o mesmo evento do provedor é registrado uma única vez.
            $table->unique(['provider', 'external_event_id']);
        });
        DB::statement("alter table billing.payment_events add constraint payment_events_status_check check (processing_status in ('received', 'processed', 'ignored', 'failed'))");

        Schema::create('billing.subscription_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('subscription_id');
            $table->string('from_status', 12)->nullable();
            $table->string('to_status', 12);
            $table->string('source', 20);
            $table->string('reason', 255)->nullable();
            $table->foreignUuid('payment_event_id')->nullable()->constrained('billing.payment_events')->restrictOnDelete();
            $table->timestampTz('occurred_at')->useCurrent();

            $table->foreign(['tenant_id', 'subscription_id'])->references(['tenant_id', 'id'])->on('billing.subscriptions')->restrictOnDelete();
            $table->index(['tenant_id', 'subscription_id', 'occurred_at']);
        });
        DB::statement("alter table billing.subscription_events add constraint subscription_events_source_check check (source in ('system', 'provider', 'user'))");

        Schema::create('billing.payment_transactions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('subscription_id');
            $table->string('provider', 30);
            $table->boolean('is_simulated');
            $table->string('provider_reference', 120);
            $table->decimal('amount', 12, 2);
            $table->char('currency', 3);
            $table->string('status', 12);
            $table->string('failure_reason', 255)->nullable();
            $table->foreignUuid('payment_event_id')->nullable()->constrained('billing.payment_events')->restrictOnDelete();
            $table->timestampTz('occurred_at');
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'subscription_id'])->references(['tenant_id', 'id'])->on('billing.subscriptions')->restrictOnDelete();
            $table->unique(['provider', 'provider_reference']);
            $table->index(['tenant_id', 'subscription_id', 'occurred_at']);
        });
        DB::statement('alter table billing.payment_transactions add constraint payment_transactions_amount_check check (amount >= 0)');
        DB::statement("alter table billing.payment_transactions add constraint payment_transactions_status_check check (status in ('pending', 'succeeded', 'failed', 'refunded'))");

        foreach (self::TENANT_TABLES as $table) {
            RowLevelSecurity::enable($table);
        }

        // Resolve o tenant de um evento do provedor antes de existir contexto:
        // devolve só o tenant_id, por referência exata, com search_path fixo.
        DB::statement(<<<'SQL'
            create or replace function billing.tenant_for_provider_subscription(p_provider text, p_reference text)
            returns uuid language sql stable security definer set search_path = pg_catalog, billing
            as $$ select tenant_id from billing.subscriptions where provider = p_provider and provider_subscription_ref = p_reference $$
            SQL);
        DB::statement('revoke all on function billing.tenant_for_provider_subscription(text, text) from public');

        $this->grantRuntime();
    }

    public function down(): void
    {
        DB::statement('drop function if exists billing.tenant_for_provider_subscription(text, text)');
        Schema::dropIfExists('billing.payment_transactions');
        Schema::dropIfExists('billing.subscription_events');
        Schema::dropIfExists('billing.payment_events');
        Schema::dropIfExists('billing.subscriptions');
        Schema::dropIfExists('billing.plans');
        DB::statement('drop schema if exists billing');
    }

    private function grantRuntime(): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        DB::statement("grant usage on schema billing to {$role}");
        DB::statement("grant select on billing.plans to {$role}");
        DB::statement("grant select, insert, update on billing.subscriptions, billing.payment_transactions to {$role}");
        // Histórico de transições: somente inclusão e leitura (append-only).
        DB::statement("grant select, insert on billing.subscription_events to {$role}");
        // Caixa de webhooks: o payload bruto do provedor não é legível pelo runtime.
        DB::statement("grant insert on billing.payment_events to {$role}");
        DB::statement("grant select (id, provider, external_event_id, event_type, processing_status, subscription_id, received_at, processed_at) on billing.payment_events to {$role}");
        DB::statement("grant update (processing_status, processing_note, subscription_id, processed_at) on billing.payment_events to {$role}");
        DB::statement("grant execute on function billing.tenant_for_provider_subscription(text, text) to {$role}");
    }
};
