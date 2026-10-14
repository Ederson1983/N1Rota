<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Funil comercial (Sprint 06, ADR-0010): interessados, intenções de
 * contratação antes da conta existir, sessões de checkout do provedor,
 * tokens de ativação (somente hash), eventos do funil e despachos de
 * conversão para plataformas de anúncio.
 *
 * Nada aqui pertence a um tenant: a conta só é criada depois do pagamento
 * confirmado pelo provedor. Os lançamentos financeiros dos motoristas
 * continuam isolados por RLS e não são lidos por estas tabelas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create schema if not exists sales');

        Schema::table('billing.plans', function (Blueprint $table): void {
            // Plano fictício de testes: nunca é oferecido fora de local/testing.
            $table->boolean('is_test')->default(false);
        });

        Schema::create('sales.leads', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email', 254)->unique();
            $table->string('name', 120);
            $table->timestampsTz();
        });
        DB::statement('alter table sales.leads add constraint leads_email_lowercase_check check (email = lower(email))');

        Schema::create('sales.checkout_intents', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Identificador exposto em URLs: aleatório, não sequencial.
            $table->string('public_id', 40)->unique();
            $table->foreignUuid('lead_id')->nullable()->constrained('sales.leads')->nullOnDelete();
            $table->foreignUuid('plan_id')->constrained('billing.plans')->restrictOnDelete();
            $table->string('status', 20);
            // Conta existente (contratação após login) ou conta provisionada após o pagamento.
            $table->foreignUuid('user_id')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->foreignUuid('tenant_id')->nullable()->constrained('core.tenants')->restrictOnDelete();
            $table->string('provider', 30)->nullable();
            $table->boolean('is_simulated')->default(false);
            $table->string('provider_subscription_ref', 120)->nullable();
            $table->jsonb('attribution')->default('{}');
            $table->jsonb('consent')->default('{}');
            $table->string('review_reason', 255)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('activated_at')->nullable();
            $table->timestampsTz();

            $table->unique(['provider', 'provider_subscription_ref']);
            $table->index(['status', 'created_at']);
        });
        DB::statement("alter table sales.checkout_intents add constraint checkout_intents_status_check check (status in ('identified', 'checkout_open', 'payment_pending', 'payment_declined', 'abandoned', 'paid', 'activated', 'expired', 'requires_review'))");

        Schema::create('sales.checkout_sessions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('intent_id')->constrained('sales.checkout_intents')->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('provider_reference', 120);
            $table->string('checkout_url', 500)->nullable();
            $table->string('status', 12)->default('open');
            // Event ID do InitiateCheckout: o mesmo no navegador e no servidor (deduplicação).
            $table->uuid('initiate_event_id');
            $table->timestampTz('expires_at');
            $table->timestampsTz();

            $table->unique(['provider', 'provider_reference']);
            $table->index(['intent_id', 'created_at']);
        });
        DB::statement("alter table sales.checkout_sessions add constraint checkout_sessions_status_check check (status in ('open', 'pending', 'paid', 'declined', 'canceled', 'expired'))");

        Schema::create('sales.activation_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('core.users')->cascadeOnDelete();
            $table->foreignUuid('intent_id')->constrained('sales.checkout_intents')->cascadeOnDelete();
            // SHA-256 do token; o valor em claro só existe no e-mail enviado.
            $table->char('token_hash', 64)->unique();
            $table->timestampTz('expires_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('sales.funnel_events', function (Blueprint $table): void {
            // O id é o Event ID compartilhado com Meta/Google para deduplicação.
            $table->uuid('id')->primary();
            $table->string('event_name', 30);
            $table->foreignUuid('intent_id')->nullable()->constrained('sales.checkout_intents')->nullOnDelete();
            $table->uuid('subscription_id')->nullable();
            $table->string('source', 10);
            $table->string('path', 200)->nullable();
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 100)->nullable();
            $table->decimal('value', 12, 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->boolean('is_simulated')->default(false);
            $table->timestampTz('occurred_at')->useCurrent();

            $table->index(['event_name', 'occurred_at']);
        });
        DB::statement("alter table sales.funnel_events add constraint funnel_events_name_check check (event_name in ('landing_view', 'lead', 'initiate_checkout', 'payment_pending', 'payment_declined', 'purchase', 'account_activated', 'subscription_renewed', 'duplicate_payment'))");
        DB::statement("alter table sales.funnel_events add constraint funnel_events_source_check check (source in ('browser', 'server'))");
        // Uma única compra por intenção e por assinatura, mesmo com webhooks repetidos ou simultâneos.
        DB::statement("create unique index funnel_events_one_purchase_per_intent on sales.funnel_events (intent_id) where event_name = 'purchase' and intent_id is not null");
        DB::statement("create unique index funnel_events_one_purchase_per_subscription on sales.funnel_events (subscription_id) where event_name = 'purchase' and subscription_id is not null");
        DB::statement("create unique index funnel_events_once_per_intent on sales.funnel_events (intent_id, event_name) where event_name in ('lead', 'account_activated') and intent_id is not null");

        Schema::create('sales.conversion_dispatches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('funnel_event_id')->constrained('sales.funnel_events')->cascadeOnDelete();
            $table->string('platform', 10);
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 255)->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();

            // Uma conversão por evento e plataforma: reenvios nunca duplicam.
            $table->unique(['funnel_event_id', 'platform']);
        });
        DB::statement("alter table sales.conversion_dispatches add constraint conversion_dispatches_platform_check check (platform in ('meta', 'google'))");
        DB::statement("alter table sales.conversion_dispatches add constraint conversion_dispatches_status_check check (status in ('pending', 'sent', 'failed', 'disabled', 'no_consent'))");

        $this->grantRuntime();
    }

    public function down(): void
    {
        foreach (['conversion_dispatches', 'funnel_events', 'activation_tokens', 'checkout_sessions', 'checkout_intents', 'leads'] as $table) {
            Schema::dropIfExists("sales.{$table}");
        }
        DB::statement('drop schema if exists sales');
        Schema::table('billing.plans', fn (Blueprint $table) => $table->dropColumn('is_test'));
    }

    private function grantRuntime(): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        DB::statement("grant usage on schema sales to {$role}");
        DB::statement("grant select, insert, update on sales.leads, sales.checkout_intents, sales.checkout_sessions, sales.activation_tokens, sales.conversion_dispatches to {$role}");
        // Eventos do funil: inclusão e leitura (append-only).
        DB::statement("grant select, insert on sales.funnel_events to {$role}");
        // Retenção: limpeza de atribuição e de interessados sem contratação.
        DB::statement("grant delete on sales.leads to {$role}");
    }
};
