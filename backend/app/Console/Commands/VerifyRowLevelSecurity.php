<?php

namespace App\Console\Commands;

use App\Domain\Tenancy\Database\RlsAudit;
use Illuminate\Console\Command;

/**
 * Confere, pela conexão de runtime, que a identidade da aplicação está
 * sujeita ao RLS e que toda tabela de tenant tem a política forçada.
 */
final class VerifyRowLevelSecurity extends Command
{
    protected $signature = 'n1rota:db:verify-rls';

    protected $description = 'Verifica a role de runtime e as políticas de Row-Level Security';

    public function handle(RlsAudit $audit): int
    {
        $report = $audit->run();

        $this->line("Role de runtime: {$report['role']}");
        $this->table(['Tabela', 'RLS', 'FORCE', 'Política'], array_map(
            fn (array $table) => [$table['table'], $this->flag($table['enabled']), $this->flag($table['forced']), $this->flag($table['has_policy'])],
            $report['tables'],
        ));

        foreach ($report['problems'] as $problem) {
            $this->error($problem);
        }

        if ($report['problems'] !== []) {
            return self::FAILURE;
        }

        $this->info('RLS efetivo para a identidade de runtime.');

        return self::SUCCESS;
    }

    private function flag(bool $value): string
    {
        return $value ? 'sim' : 'NÃO';
    }
}
