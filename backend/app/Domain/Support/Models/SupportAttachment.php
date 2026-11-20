<?php

namespace App\Domain\Support\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Anexo de uma resposta da equipe recebida da Nissitech Central: guardado em disco privado depois
 * da busca servidor a servidor e da validação (CentralAttachments).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $ticket_id
 * @property string $message_id
 * @property string $central_attachment_id
 * @property string $name
 * @property string $content_type
 * @property int $size_bytes
 * @property string $sha256
 * @property string $status
 * @property int $attempts
 * @property string|null $last_error
 * @property string|null $storage_path
 * @property CarbonImmutable|null $available_at
 */
class SupportAttachment extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'support.attachments';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer', 'attempts' => 'integer', 'available_at' => 'immutable_datetime', 'next_attempt_at' => 'immutable_datetime'];
    }
}
