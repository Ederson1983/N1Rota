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
}
