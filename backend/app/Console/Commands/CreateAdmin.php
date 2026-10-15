<?php

namespace App\Console\Commands;

use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Cria um membro da equipe Nissitech para o painel. Não existe senha fixa:
 * uma senha forte é gerada e exibida uma única vez.
 */
final class CreateAdmin extends Command
{
    protected $signature = 'n1rota:admin:create {email} {name} {--role=viewer : viewer, manager ou owner (owner só fora de produção)}';

    protected $description = 'Cria um administrador do painel Nissitech com senha aleatória';

    public function handle(): int
    {
        $data = ['email' => mb_strtolower(trim((string) $this->argument('email'))), 'name' => $this->argument('name'), 'role' => $this->option('role')];

        $validator = Validator::make($data, [
            'email' => ['required', 'email', 'max:254', 'unique:'.AdminUser::class.',email'],
            'name' => ['required', 'string', 'max:120'],
            'role' => ['required', 'in:'.implode(',', array_column(AdminRole::cases(), 'value'))],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        // Proprietário em produção só pelo provisionamento interativo e confirmado.
        if ($data['role'] === AdminRole::Owner->value && app()->isProduction()) {
            $this->error('Em produção, proprietários são criados apenas com n1rota:admin:provision --production.');

            return self::FAILURE;
        }

        $password = Str::password(24);
        AdminUser::create([...$data, 'password' => $password]);

        $this->info("Administrador criado: {$data['email']} ({$data['role']}).");
        $this->warn("Senha (exibida uma única vez): {$password}");

        return self::SUCCESS;
    }
}
