<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Anexos das respostas da equipe recebidas da Nissitech Central (fechamento do E4, §7).
 *
 * A Central envia em message.attachments uma referência protegida (id, nome, tipo, tamanho, sha256);
 * o N1Rota busca o arquivo servidor a servidor (HMAC da integração), valida e guarda em disco
 * privado. O titular baixa pelo próprio N1Rota — nunca é enviado à Central.
 *  - support.attachments: por titular (RLS), ligado ao protocolo e à mensagem; único por
 *    (mensagem, anexo da Central) — reentrega não duplica;
 *  - estado: pending → available | failed (tentativas e próxima tentativa) | rejected (referência
 *    fora do contrato); a mensagem nunca depende do anexo;
 *  - support.attachments_due(): lista (id, tenant) das buscas vencidas para o worker, sem expor
 *    conteúdo de outros titulares (SECURITY DEFINER, só ids).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support.attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('ticket_id');
            $table->uuid('message_id');
            $table->uuid('central_attachment_id');
            $table->string('name', 255);
            $table->string('content_type', 120);
            $table->bigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->string('status', 12)->default('pending');
            $table->integer('attempts')->default(0);
            $table->timestampTz('next_attempt_at', 6)->nullable();
            $table->string('last_error', 300)->nullable();
            $table->string('storage_path', 400)->nullable();
            $table->timestampTz('available_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->foreign(['tenant_id', 'ticket_id'])->references(['tenant_id', 'id'])->on('support.tickets')->restrictOnDelete();
            $table->foreign('message_id')->references('id')->on('support.messages')->restrictOnDelete();
            $table->unique(['message_id', 'central_attachment_id']);
            $table->index(['tenant_id', 'ticket_id']);
        });
        DB::statement("alter table support.attachments add constraint attachments_status_check check (status in ('pending', 'available', 'failed', 'rejected'))");
        DB::statement("alter table support.attachments add constraint attachments_available_coherent check ((status = 'available') = (storage_path is not null and available_at is not null))");
        DB::statement('alter table support.attachments add constraint attachments_size_check check (size_bytes between 0 and 26214400)');
        DB::statement("create index attachments_due_index on support.attachments (next_attempt_at) where status = 'pending'");
        RowLevelSecurity::enable('support.attachments');

        DB::statement(<<<'SQL'
            create or replace function support.attachments_due(p_limit integer)
            returns table (id uuid, tenant_id uuid)
            language sql stable security definer set search_path = pg_catalog, support
            as $$
                select a.id, a.tenant_id from support.attachments a
                where a.status = 'pending' and (a.next_attempt_at is null or a.next_attempt_at <= now())
                order by a.next_attempt_at nulls first, a.id
                limit least(greatest(p_limit, 1), 100)
            $$
            SQL);
        DB::statement(<<<'SQL'
            create or replace function support.attachments_failed(p_limit integer)
            returns table (id uuid, tenant_id uuid)
            language sql stable security definer set search_path = pg_catalog, support
            as $$
                select a.id, a.tenant_id from support.attachments a where a.status = 'failed'
                order by a.updated_at, a.id limit least(greatest(p_limit, 1), 500)
            $$
            SQL);
        DB::statement('revoke all on function support.attachments_due(integer), support.attachments_failed(integer) from public');

        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }
        // DELETE só para a exclusão de conta do titular (LGPD), como nas mensagens.
        DB::statement("grant select, insert, update, delete on support.attachments to {$role}");
        DB::statement("grant execute on function support.attachments_due(integer), support.attachments_failed(integer) to {$role}");
    }

    public function down(): void
    {
        DB::statement('drop function if exists support.attachments_failed(integer)');
        DB::statement('drop function if exists support.attachments_due(integer)');
        Schema::dropIfExists('support.attachments');
    }
};
