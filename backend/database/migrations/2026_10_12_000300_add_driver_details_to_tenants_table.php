<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dados do motorista (M13) equivalentes ao rl_global do Rota Livre: cidade e
 * plataformas utilizadas. Ficam no tenant porque são comuns aos perfis
 * owner/renter; parâmetros financeiros continuam separados por perfil.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('core.tenants', function (Blueprint $table) {
            $table->string('city', 120)->nullable();
            // Lista curta de códigos de plataforma; JSONB evita tabela de junção para 4 valores.
            $table->jsonb('platforms')->default(DB::raw("'[]'::jsonb"));
        });

        DB::statement("ALTER TABLE core.tenants ADD CONSTRAINT tenants_platforms_array_check CHECK (jsonb_typeof(platforms) = 'array')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE core.tenants DROP CONSTRAINT IF EXISTS tenants_platforms_array_check');

        Schema::table('core.tenants', function (Blueprint $table) {
            $table->dropColumn(['city', 'platforms']);
        });
    }
};
