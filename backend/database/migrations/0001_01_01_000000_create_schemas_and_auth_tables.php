<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Schemas lógicos compartilhados (doc. mestre §6.2) e tabelas de suporte
 * à autenticação por sessão. Schemas NÃO são criados por assinante.
 */
return new class extends Migration
{
    private const SCHEMAS = ['core', 'finance'];

    public function up(): void
    {
        foreach (self::SCHEMAS as $schema) {
            DB::statement("CREATE SCHEMA IF NOT EXISTS {$schema}");
        }

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');

        foreach (array_reverse(self::SCHEMAS) as $schema) {
            DB::statement("DROP SCHEMA IF EXISTS {$schema} RESTRICT");
        }
    }
};
