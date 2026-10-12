<?php

namespace Database\Seeders;

use App\Domain\Finance\Enums\ProfileType;
use App\Domain\Identity\Actions\RegisterDriver;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Conta de demonstração para desenvolvimento local. Nunca executa fora do
 * ambiente "local".
 */
class DatabaseSeeder extends Seeder
{
    public const DEMO_EMAIL = 'motorista.demo@n1rota.local';

    public function run(RegisterDriver $registerDriver): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('O seeder de demonstração só pode ser executado no ambiente local.');
        }

        if (User::query()->where('email', self::DEMO_EMAIL)->exists()) {
            $this->command?->info('Conta de demonstração já existente.');

            return;
        }

        // Nenhuma senha fixa no repositório: informada no .env local ou gerada agora.
        $password = (string) (env('N1ROTA_DEMO_PASSWORD') ?: Str::password(16, symbols: false));

        $registerDriver->handle('Motorista Demo', self::DEMO_EMAIL, $password, ProfileType::Owner)
            ->markEmailAsVerified();

        $this->command?->info('Conta de demonstração criada: '.self::DEMO_EMAIL.' / '.$password);
    }
}
