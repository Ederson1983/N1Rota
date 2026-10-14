<?php

namespace App\Domain\Sales\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Interessado identificado no funil (nome e e-mail). Um registro por
 * e-mail: tentativas repetidas reaproveitam o mesmo, sem duplicar dados
 * pessoais por tentativa.
 *
 * @property string $id
 * @property string $email
 * @property string $name
 */
class Lead extends Model
{
    use HasUuids;

    protected $table = 'sales.leads';

    protected $fillable = ['email', 'name'];

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value): string => mb_strtolower(trim($value)));
    }
}
