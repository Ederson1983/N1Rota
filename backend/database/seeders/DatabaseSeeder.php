<?php

namespace Database\Seeders;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Conta de demonstração para desenvolvimento local. Nunca executa fora do
 * ambiente "local".
 */
class DatabaseSeeder extends Seeder
{
    public const DEMO_EMAIL = 'motorista.demo@n1rota.local';

    public const DEMO_PASSWORD = 'demo12345';

    public function run(RegisterDriver $registerDriver): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('O seeder de demonstração só pode ser executado no ambiente local.');
        }

        if (User::query()->where('email', self::DEMO_EMAIL)->exists()) {
            $this->command?->info('Conta de demonstração já existente.');

            return;
        }

        $registerDriver->handle('Motorista Demo', self::DEMO_EMAIL, self::DEMO_PASSWORD, ProfileType::Owner);

        $this->command?->info('Conta de demonstração criada: '.self::DEMO_EMAIL.' / '.self::DEMO_PASSWORD);
    }
}
