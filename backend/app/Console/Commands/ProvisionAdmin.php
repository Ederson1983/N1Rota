<?php

namespace App\Console\Commands;

use App\Domain\Admin\AdminAudit;
use App\Domain\Admin\Enums\AdminRole;
use App\Domain\Admin\Models\AdminUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Provisiona (ou recupera) a conta do painel Nissitech de forma segura e
 * idempotente:
 *
 * - a senha é digitada de forma oculta e confirmada; nunca é exibida,
 *   registrada em log, aceita por argumento ou gravada fora do hash;
 * - executado de novo para o mesmo e-mail, redefine a senha e reativa a
 *   conta (recuperação de acesso), sem criar duplicatas;
 * - contas do painel ficam em core.admin_users, separadas dos motoristas:
 *   um motorista com o mesmo e-mail não ganha nenhum privilégio;
 * - em produção, criar ou promover um "owner" exige --production e a
 *   digitação do e-mail como confirmação; sem terminal interativo, recusa.
 */
final class ProvisionAdmin extends Command
{
    private const MIN_PASSWORD = 12;

    protected $signature = 'n1rota:admin:provision
        {--email= : E-mail da conta do painel (ex.: nissilab.tech@gmail.com)}
        {--name=Equipe Nissitech : Nome exibido}
        {--role=owner : viewer, manager ou owner}
        {--production : Confirma a operação em produção}';

    protected $description = 'Cria ou recupera uma conta do painel Nissitech com senha definida de forma interativa';

    public function handle(AdminAudit $audit): int
    {
        $email = mb_strtolower(trim((string) $this->option('email')));
        $role = AdminRole::tryFrom((string) $this->option('role'));
        $name = trim((string) $this->option('name'));

        $validator = Validator::make(['email' => $email, 'name' => $name], [
            'email' => ['required', 'email', 'max:254'],
            'name' => ['required', 'string', 'max:120'],
        ], attributes: ['email' => 'e-mail', 'name' => 'nome']);

        if ($validator->fails() || $role === null) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
            if ($role === null) {
                $this->error('Papel inválido: use viewer, manager ou owner.');
            }

            return self::FAILURE;
        }

        if (! $this->input->isInteractive()) {
            $this->error('Execute em um terminal interativo: a senha é digitada de forma oculta e nunca aceita por argumento.');

            return self::FAILURE;
        }

        $existing = AdminUser::query()->where('email', $email)->first();

        if (app()->isProduction() && $role === AdminRole::Owner && ! $this->confirmProduction($email)) {
            return self::FAILURE;
        }

        $this->line($existing === null
            ? "Criando a conta do painel {$email} ({$role->label()})."
            : "A conta {$email} já existe: a senha será redefinida e a conta reativada.");

        $password = $this->askPassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $admin = DB::transaction(function () use ($existing, $email, $name, $role, $password): AdminUser {
            $admin = $existing ?? new AdminUser(['email' => $email]);
            $admin->name = $existing?->name ?? $name;
            $admin->role = $role;
            $admin->password = $password;
            $admin->status = 'active';
            // Sessões abertas com a senha anterior deixam de valer.
            $admin->remember_token = null;
            $admin->save();

            return $admin;
        });

        $audit->record($admin, $existing === null ? 'admin.provisioned' : 'admin.access_recovered', 'admin_user', $admin->getKey(), [
            'role' => $role->value,
            'channel' => 'cli',
        ]);

        $this->info("Conta do painel pronta: {$email} ({$role->label()}). Acesse /admin e entre com o e-mail e a senha definidos.");

        return self::SUCCESS;
    }

    private function askPassword(): ?string
    {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $password = (string) $this->secret('Senha do painel (mínimo '.self::MIN_PASSWORD.' caracteres, com letras maiúsculas, minúsculas, números e símbolo)');
            $confirmation = (string) $this->secret('Repita a senha');

            if ($password !== $confirmation) {
                $this->error('As senhas não conferem.');

                continue;
            }

            $validator = Validator::make(['password' => $password], [
                'password' => ['required', 'max:128', Password::min(self::MIN_PASSWORD)->mixedCase()->numbers()->symbols()],
            ], attributes: ['password' => 'senha']);

            if ($validator->passes()) {
                return $password;
            }

            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }
        }

        $this->error('Nenhuma senha válida informada. Nada foi alterado.');

        return null;
    }

    private function confirmProduction(string $email): bool
    {
        if (! $this->option('production')) {
            $this->error('Em produção, criar ou promover um proprietário exige --production.');

            return false;
        }

        if ($this->ask("Ambiente de PRODUÇÃO. Digite o e-mail {$email} para confirmar") !== $email) {
            $this->error('Confirmação não conferiu. Nada foi alterado.');

            return false;
        }

        return true;
    }
}
