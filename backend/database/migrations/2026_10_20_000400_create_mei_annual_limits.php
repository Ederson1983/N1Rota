<?php

use App\Domain\Tenancy\Database\RowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Limite anual do MEI por ANO de referência (antes: um valor único por conta,
 * aplicado a qualquer ano consultado).
 *
 * Migração dos dados existentes, sem inventar valores:
 * - o limite antigo (core.tenants.mei_annual_limit) é copiado para o ano em que
 *   foi informado (data da última gravação da conta, no fuso da conta), com
 *   origem "legacy" para identificação;
 * - a coluna antiga NÃO é apagada (fica como registro e permite reverter);
 * - nenhum outro ano recebe valor: sem limite informado, o sistema pede que o
 *   motorista informe (decisão pendente registrada na documentação).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('finance.mei_annual_limits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('core.tenants')->restrictOnDelete();
            $table->smallInteger('year');
            $table->decimal('annual_limit', 18, 2);
            // legacy = copiado do valor único antigo; user = informado no ano pelo motorista.
            $table->string('source', 10)->default('user');
            $table->foreignUuid('updated_by')->nullable()->constrained('core.users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'year']);
        });

        DB::statement('alter table finance.mei_annual_limits add constraint mei_annual_limits_values_check
            check (annual_limit > 0 and year between 2000 and 2100 and source in (\'legacy\', \'user\'))');
        RowLevelSecurity::enable('finance.mei_annual_limits');

        DB::statement("insert into finance.mei_annual_limits (id, tenant_id, year, annual_limit, source, created_at, updated_at)
            select gen_random_uuid(), t.id, extract(year from (t.updated_at at time zone t.timezone))::smallint,
                   t.mei_annual_limit, 'legacy', now(), now()
              from core.tenants t
             where t.mei_annual_limit is not null");
    }

    public function down(): void
    {
        // Não apaga em silêncio limites informados depois da migração.
        if (DB::scalar("select count(*) from finance.mei_annual_limits where source = 'user'") > 0) {
            throw new RuntimeException('Há limites anuais informados por motoristas; a reversão apagaria dados.');
        }

        Schema::dropIfExists('finance.mei_annual_limits');
    }
};
