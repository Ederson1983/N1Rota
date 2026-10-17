<?php

namespace Tests\Feature\Admin;

use App\Domain\Admin\Models\AdminUser;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Tests\Concerns\RefreshTestDatabase;
use Tests\TestCase;

/** n1rota:admin:create exibe exatamente a senha gravada (sem perder caracteres na formatação). */
final class CreateAdminTest extends TestCase
{
    use RefreshTestDatabase;

    public function test_console_escape_keeps_passwords_with_backslash_and_tags_intact(): void
    {
        $tricky = 'Ab1\\<info>x\\<y</>z';

        $this->assertSame($tricky, (new OutputFormatter(true))->format(OutputFormatter::escape($tricky)));
    }

    public function test_displayed_password_is_the_stored_one(): void
    {
        foreach (range(1, 20) as $i) {
            Artisan::call('n1rota:admin:create', ['email' => "equipe{$i}@nissitech.test", 'name' => 'Equipe', '--role' => 'viewer']);
            preg_match('/Senha \(exibida uma única vez\): (\S+)/', Artisan::output(), $match);

            $this->assertSame(24, mb_strlen($match[1] ?? ''));
            $this->assertTrue(Hash::check($match[1], AdminUser::query()->where('email', "equipe{$i}@nissitech.test")->sole()->password));
        }
    }
}
