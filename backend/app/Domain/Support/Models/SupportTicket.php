<?php

namespace App\Domain\Support\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Protocolo de suporte do titular (defeito, dúvida, solicitação ou pedido de contato). O N1Rota é a
 * origem do protocolo e das mensagens do cliente; central_status/central_version espelham o
 * andamento da equipe recebido da Nissitech Central.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $protocol
 * @property string $kind
 * @property string $subject
 * @property string $status
 * @property string $central_status
 * @property int $central_version
 * @property string|null $product_version
 * @property string|null $origin_reference
 * @property array<string, string>|null $contact_preference
 * @property string $created_by
 * @property CarbonImmutable|null $closed_at
 */
class SupportTicket extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'support.tickets';

    protected $fillable = ['kind', 'subject', 'product_version', 'origin_reference', 'contact_preference'];

    protected $attributes = [
        'status' => 'open',
        'central_status' => 'open',
        'central_version' => 0,
        'product_version' => null,
        'origin_reference' => null,
        'contact_preference' => null,
        'closed_at' => null,
    ];

    protected function casts(): array
    {
        return [
            'central_version' => 'integer',
            'contact_preference' => 'array',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** @return HasMany<SupportMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class, 'ticket_id')->orderBy('created_at')->orderBy('id');
    }
}
