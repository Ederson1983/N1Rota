<?php

namespace Tests\Concerns;

use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;

/**
 * RefreshDatabase com trava de segurança: só recria o schema em bancos cujo
 * nome termina em "_test", impedindo a destruição do banco de desenvolvimento.
 */
trait RefreshTestDatabase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase()
    {
        $database = (string) config('database.connections.'.config('database.default').'.database');

        if (! str_ends_with($database, '_test')) {
            throw new RuntimeException("Testes recusados: o banco [{$database}] não é um banco de testes.");
        }
    }

    /**
     * O schema é recriado pela identidade de migrations; os testes em si rodam
     * com a conexão padrão, a role de runtime sujeita ao RLS (ADR-0007).
     *
     * @return array<string, mixed>
     */
    protected function migrateFreshUsing()
    {
        return [
            '--database' => config('n1rota.database.migrations_connection'),
            '--drop-views' => $this->shouldDropViews(),
            '--drop-types' => $this->shouldDropTypes(),
            '--seed' => false,
        ];
    }
}
