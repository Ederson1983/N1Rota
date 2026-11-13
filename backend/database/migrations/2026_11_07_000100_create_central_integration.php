<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Integração com a Nissitech Central (v6.3): o N1Rota continua dono do cliente, da assinatura, da
 * cobrança e do acesso; publica os acontecimentos por outbox transacional e recebe de volta o
 * andamento do atendimento.
 *
 *  - integration.central_outbox: eventos gravados NA MESMA transação do fato de negócio; o
 *    despachante (n1rota:central:dispatch) envia depois, com posse, backoff e sem depender do
 *    navegador. Falha da Central nunca desfaz a operação do produto.
 *  - integration.central_aggregates: versão crescente por registro publicado.
 *  - support.tickets / support.messages: protocolo e mensagens de suporte do titular (RLS forçado).
 *  - support.central_updates: retornos já recebidos da Central (deduplicação por update_id).
 *  - billing.payment_transactions.due_date: vencimento informado pelo provedor (antes descartado).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create schema if not exists integration');
        DB::statement('create schema if not exists support');

        Schema::create('integration.central_outbox', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('event_id')->unique();
            $table->string('event_type', 40);
            $table->string('aggregate_type', 32);
            $table->string('aggregate_id', 100);
            $table->bigInteger('aggregate_version');
            $table->timestampTz('occurred_at', 6);
            $table->uuid('correlation_id');
            $table->boolean('backfill')->default(false);
            $table->jsonb('payload');
            $table->string('status', 12)->default('pending');
            $table->integer('attempts')->default(0);
            $table->timestampTz('next_attempt_at', 6);
            $table->uuid('claim_token')->nullable();
            $table->timestampTz('lease_until', 6)->nullable();
            $table->smallInteger('last_http_status')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->timestampTz('delivered_at', 6)->nullable();
            $table->timestampTz('created_at', 6);

            $table->unique(['aggregate_type', 'aggregate_id', 'aggregate_version']);
            $table->index(['status', 'next_attempt_at', 'id']);
        });
        DB::statement("alter table integration.central_outbox add constraint central_outbox_status_check check (status in ('pending', 'sending', 'delivered', 'failed'))");
        DB::statement("alter table integration.central_outbox add constraint central_outbox_claim_check check ((status = 'sending') = (claim_token is not null))");

        Schema::create('integration.central_aggregates', function (Blueprint $table): void {
            $table->string('aggregate_type', 32);
            $table->string('aggregate_id', 100);
            $table->bigInteger('version');
            $table->primary(['aggregate_type', 'aggregate_id']);
        });

        Schema::create('support.tickets', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('protocol', 40)->unique();
            $table->string('kind', 16);
            $table->string('subject', 200);
            $table->string('status', 12)->default('open');
            // Andamento informado pela Central (equipe); só avança com versão maior.
            $table->string('central_status', 24)->default('open');
            $table->bigInteger('central_version')->default(0);
            $table->string('product_version', 64)->nullable();
            $table->string('origin_reference', 300)->nullable();
            $table->jsonb('contact_preference')->nullable();
            $table->foreignUuid('created_by')->constrained('core.users')->restrictOnDelete();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->foreign('tenant_id')->references('id')->on('core.tenants')->restrictOnDelete();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'created_at']);
        });
        DB::statement("alter table support.tickets add constraint tickets_kind_check check (kind in ('bug', 'question', 'request', 'contact'))");
        DB::statement("alter table support.tickets add constraint tickets_status_check check (status in ('open', 'closed'))");
        DB::statement("alter table support.tickets add constraint tickets_central_status_check check (central_status in ('open', 'in_progress', 'waiting_customer', 'resolved', 'closed'))");

        Schema::create('support.messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('ticket_id');
            $table->string('author', 12);
            $table->string('author_name', 80)->nullable();
            $table->text('body');
            // Mensagem da equipe recebida da Central (deduplicação do retorno).
            $table->uuid('central_message_id')->nullable()->unique();
            $table->foreignUuid('created_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampTz('created_at', 6);

            $table->foreign(['tenant_id', 'ticket_id'])->references(['tenant_id', 'id'])->on('support.tickets')->restrictOnDelete();
            $table->index(['tenant_id', 'ticket_id', 'created_at']);
        });
        DB::statement("alter table support.messages add constraint messages_author_check check (author in ('customer', 'team'))");
        DB::statement("alter table support.messages add constraint messages_author_coherent check ((author = 'customer' and created_by is not null and central_message_id is null) or (author = 'team' and central_message_id is not null))");
        DB::statement('alter table support.messages add constraint messages_body_check check (length(body) between 1 and 5000)');

        Schema::create('support.central_updates', function (Blueprint $table): void {
            $table->uuid('update_id')->primary();
            $table->char('payload_hash', 64);
            $table->string('protocol', 40);
            $table->string('outcome', 12);
            $table->string('note', 255)->nullable();
            $table->timestampTz('received_at', 6);
        });

        Schema::table('billing.payment_transactions', function (Blueprint $table): void {
            $table->date('due_date')->nullable();
        });

        foreach (['support.tickets', 'support.messages'] as $table) {
            RowLevelSecurity::enable($table);
        }

        // Resolve o tenant de um retorno da Central pelo protocolo exato (só o tenant_id).
        DB::statement(<<<'SQL'
            create or replace function support.tenant_for_protocol(p_protocol text)
            returns uuid language sql stable security definer set search_path = pg_catalog, support
            as $$ select tenant_id from support.tickets where protocol = p_protocol $$
            SQL);
        DB::statement('revoke all on function support.tenant_for_protocol(text) from public');

        // Painel Nissitech (somente leitura): protocolos de todos os titulares. O atendimento é feito na
        // Central (fila única); aqui a equipe consulta e navega até lá.
        DB::statement(<<<'SQL'
            create or replace function admin.support_tickets(p_status text, p_limit integer, p_offset integer, p_protocol text)
            returns table (protocol text, kind text, subject text, status text, central_status text, product_version text,
                           origin_reference text, account text, messages integer, created_at timestamptz, updated_at timestamptz, total bigint)
            language sql stable security definer set search_path = pg_catalog, support, core
            as $$
                select t.protocol::text, t.kind::text, t.subject::text, t.status::text, t.central_status::text, t.product_version::text,
                       t.origin_reference::text, tn.display_name::text, (select count(*)::integer from support.messages m where m.ticket_id = t.id),
                       t.created_at, t.updated_at, count(*) over ()
                from support.tickets t join core.tenants tn on tn.id = t.tenant_id
                where (p_protocol is null or t.protocol = p_protocol)
                  and (p_status is null or (p_status = 'open' and t.status = 'open' and t.central_status not in ('resolved', 'closed'))
                   or (p_status = 'closed' and (t.status = 'closed' or t.central_status in ('resolved', 'closed'))))
                order by t.updated_at desc, t.protocol
                limit least(greatest(p_limit, 1), 100) offset greatest(p_offset, 0)
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function admin.support_ticket_messages(p_protocol text)
            returns table (author text, author_name text, body text, created_at timestamptz)
            language sql stable security definer set search_path = pg_catalog, support
            as $$
                select m.author::text, m.author_name::text, m.body, m.created_at
                from support.messages m join support.tickets t on t.id = m.ticket_id
                where t.protocol = p_protocol order by m.created_at, m.id limit 500
            $$
            SQL);
        DB::statement('revoke all on function admin.support_tickets(text, integer, integer, text), admin.support_ticket_messages(text) from public');

        $this->grantRuntime();
    }

    public function down(): void
    {
        DB::statement('drop function if exists admin.support_ticket_messages(text)');
        DB::statement('drop function if exists admin.support_tickets(text, integer, integer, text)');
        DB::statement('drop function if exists support.tenant_for_protocol(text)');
        Schema::table('billing.payment_transactions', function (Blueprint $table): void {
            $table->dropColumn('due_date');
        });
        Schema::dropIfExists('support.central_updates');
        Schema::dropIfExists('support.messages');
        Schema::dropIfExists('support.tickets');
        Schema::dropIfExists('integration.central_aggregates');
        Schema::dropIfExists('integration.central_outbox');
        DB::statement('drop schema if exists support');
        DB::statement('drop schema if exists integration');
    }

    private function grantRuntime(): void
    {
        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");

        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }

        DB::statement("grant usage on schema integration, support to {$role}");
        DB::statement("grant select, insert, update on integration.central_outbox, integration.central_aggregates to {$role}");
        // DELETE só para a exclusão de conta (LGPD, ProcessAccountDeletion), como nas tabelas de finance.
        DB::statement("grant select, insert, update, delete on support.tickets to {$role}");
        // Mensagens: inclusão e leitura (sem UPDATE); DELETE apenas para a exclusão de conta do titular.
        DB::statement("grant select, insert, delete on support.messages to {$role}");
        DB::statement("grant select, insert on support.central_updates to {$role}");
        DB::statement("grant execute on function support.tenant_for_protocol(text), admin.support_tickets(text, integer, integer, text), admin.support_ticket_messages(text) to {$role}");
    }
};
