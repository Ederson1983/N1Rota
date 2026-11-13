<?php

namespace App\Domain\Support\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Mensagem do protocolo: do titular (created_by) ou da equipe (recebida da Central, central_message_id).
 * Somente inclusão.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $ticket_id
 * @property string $author
 * @property string|null $author_name
 * @property string $body
 * @property string|null $central_message_id
 * @property string|null $created_by
 * @property CarbonImmutable $created_at
 */
class SupportMessage extends Model
{
    use BelongsToTenant, HasUuids;

    public const UPDATED_AT = null;

    protected $table = 'support.messages';

    protected $fillable = ['author', 'author_name', 'body'];

    protected $attributes = ['author_name' => null, 'central_message_id' => null, 'created_by' => null];

    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }
}
