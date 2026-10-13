<?php

namespace App\Domain\Admin\Models;

use App\Domain\Admin\Enums\AdminRole;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * Membro da equipe Nissitech com acesso ao painel. Não pertence a nenhum
 * tenant e não autentica nas rotas dos motoristas (guard "admin").
 *
 * @property string $id
 * @property string $name
 * @property string $email
 * @property AdminRole $role
 * @property string $status
 */
#[Hidden(['password', 'remember_token'])]
class AdminUser extends Authenticatable
{
    use HasUuids;

    protected $table = 'core.admin_users';

    protected $fillable = ['name', 'email', 'password', 'role'];

    protected $attributes = [
        'status' => 'active',
        'remember_token' => null,
        'last_login_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'role' => AdminRole::class,
            'last_login_at' => 'immutable_datetime',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => mb_strtolower(trim($value)));
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }
}
