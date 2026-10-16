<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sprint 07 — condições comerciais do N1Rota.
 *
 * - Plano oficial "n1rota-mensal": R$ 29,90 por mês, em BRL. Nasce RASCUNHO em
 *   todos os ambientes: publicar exige provedor de pagamento real (fora do
 *   desenvolvimento) e confirmação do preço no painel. Nada é cobrado por isto.
 * - Histórico de preços (billing.plan_prices): cada valor de cada plano com
 *   início e fim de vigência, mantido por gatilho; somente leitura no runtime.
 * - Assinatura guarda o dia-âncora da cobrança (BillingCycle) e a versão exata
 *   do Contrato de Assinatura aceita (documento + hash do texto).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing.plan_prices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('plan_id')->constrained('billing.plans')->restrictOnDelete();
            $table->decimal('price_amount', 12, 2);
            $table->char('currency', 3);
            $table->string('billing_interval', 10);
            $table->timestampTz('valid_from')->useCurrent();
            $table->timestampTz('valid_to')->nullable();

            $table->index(['plan_id', 'valid_from']);
        });

        DB::statement(<<<'SQL'
            create or replace function billing.track_plan_prices() returns trigger language plpgsql as $$
            begin
                if tg_op = 'UPDATE' and new.price_amount = old.price_amount and new.currency = old.currency
                   and new.billing_interval = old.billing_interval then
                    return new;
                end if;
                update billing.plan_prices set valid_to = now() where plan_id = new.id and valid_to is null;
                insert into billing.plan_prices (id, plan_id, price_amount, currency, billing_interval, valid_from)
                values (gen_random_uuid(), new.id, new.price_amount, new.currency, new.billing_interval, now());
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger plans_price_history after insert or update on billing.plans for each row execute function billing.track_plan_prices()');
        DB::statement(<<<'SQL'
            insert into billing.plan_prices (id, plan_id, price_amount, currency, billing_interval, valid_from)
            select gen_random_uuid(), id, price_amount, currency, billing_interval, coalesce(created_at, now()) from billing.plans
            SQL);

        Schema::table('billing.subscriptions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('billing_anchor_day')->nullable();
            $table->uuid('contract_document_id')->nullable();
            $table->char('contract_body_hash', 64)->nullable();
            $table->foreign('contract_document_id')->references('id')->on('legal.documents')->restrictOnDelete();
        });

        DB::statement(<<<'SQL'
            insert into billing.plans (id, code, name, description, price_amount, currency, billing_interval, status, is_test, created_at, updated_at)
            values (gen_random_uuid(), 'n1rota-mensal', 'N1Rota mensal',
                    'Acesso completo ao N1Rota, com carro próprio ou alugado. Cobrança mensal.',
                    29.90, 'BRL', 'month', 'draft', false, now(), now())
            on conflict (code) do nothing
            SQL);

        $role = $this->runtimeRole();
        DB::statement("grant select on billing.plan_prices to {$role}");
        DB::statement("revoke insert, update, delete, truncate on billing.plan_prices from {$role}");
    }

    public function down(): void
    {
        Schema::table('billing.subscriptions', function (Blueprint $table): void {
            $table->dropForeign(['contract_document_id']);
            $table->dropColumn(['billing_anchor_day', 'contract_document_id', 'contract_body_hash']);
        });
        DB::statement('drop trigger if exists plans_price_history on billing.plans');
        DB::statement('drop function if exists billing.track_plan_prices()');
        Schema::dropIfExists('billing.plan_prices');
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
