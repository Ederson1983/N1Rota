<?php

namespace App\Domain\Evaluation\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** Histórico somente leitura pelo titular; alterações passam pelas funções admin.*. */
class CourtesyRevocation extends Model
{
    use BelongsToTenant;

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'evaluation.courtesy_revocations';

    protected function casts(): array
    {
        return [
            'notice_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
