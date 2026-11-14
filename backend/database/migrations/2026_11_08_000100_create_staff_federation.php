<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Acesso federado da equipe pela Nissitech Central (IAM-01, projeto v6.3 §59).
 *
 *  - core.staff_identities: vínculo explícito issuer + subject (Central) → conta local do painel.
 *    Criado só depois de a própria pessoa confirmar a conta local uma vez; o e-mail nunca vincula.
 *  - core.staff_federated_sessions: cada entrada federada (federation_id da Central), com a versão
 *    e as permissões da concessão, a última revalidação e o encerramento.
 *  - core.staff_federation_events: avisos de encerramento recebidos (deduplicação por event_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('core.staff_identities', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('issuer', 300);
            $table->string('subject', 100);
            $table->foreignUuid('admin_user_id')->constrained('core.admin_users')->restrictOnDelete();
            $table->string('linked_via', 40);
            $table->timestampTz('linked_at', 6);
            $table->timestampTz('revoked_at', 6)->nullable();

            $table->unique(['issuer', 'subject']);
            $table->unique(['issuer', 'admin_user_id']);
        });
        DB::statement("alter table core.staff_identities add constraint staff_identities_linked_via_check check (linked_via in ('local_password_confirmation'))");

        Schema::create('core.staff_federated_sessions', function (Blueprint $table): void {
            $table->uuid('federation_id')->primary();
            $table->string('issuer', 300);
            $table->string('subject', 100);
            $table->foreignUuid('admin_user_id')->constrained('core.admin_users')->restrictOnDelete();
            $table->integer('grant_version');
            $table->jsonb('permissions');
            $table->timestampTz('started_at', 6);
            $table->timestampTz('verified_at', 6);
            $table->timestampTz('ended_at', 6)->nullable();
            $table->string('end_reason', 40)->nullable();

            $table->index(['admin_user_id', 'ended_at']);
        });
        DB::statement('alter table core.staff_federated_sessions add constraint staff_federated_sessions_end_check check ((ended_at is null) = (end_reason is null))');

        Schema::create('core.staff_federation_events', function (Blueprint $table): void {
            $table->uuid('event_id')->primary();
            $table->char('payload_hash', 64);
            $table->uuid('federation_id');
            $table->timestampTz('received_at', 6);
        });

        $connection = config('n1rota.database.runtime_connection');
        $role = (string) config("database.connections.{$connection}.username");
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}$/', $role) !== 1) {
            throw new RuntimeException("Nome de role de runtime inválido: [{$role}].");
        }
        DB::statement("grant select, insert, update on core.staff_identities, core.staff_federated_sessions to {$role}");
        DB::statement("grant select, insert on core.staff_federation_events to {$role}");
        DB::statement("revoke delete, truncate on core.staff_identities, core.staff_federated_sessions, core.staff_federation_events from {$role}");
    }

    public function down(): void
    {
        Schema::dropIfExists('core.staff_federation_events');
        Schema::dropIfExists('core.staff_federated_sessions');
        Schema::dropIfExists('core.staff_identities');
    }
};
