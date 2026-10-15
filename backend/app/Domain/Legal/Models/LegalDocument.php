<?php

namespace App\Domain\Legal\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Versão de um documento legal (Termos de Uso, Política de Privacidade,
 * Contrato de Assinatura). Rascunho → aprovado → publicado → retirado.
 * Fora do rascunho, título e texto são imutáveis (gatilho no banco) e o
 * SHA-256 do texto comprova exatamente o que foi aceito.
 *
 * @property string $id
 * @property string $type
 * @property int $version
 * @property string $title
 * @property string $body
 * @property string $body_hash
 * @property string $status
 * @property CarbonImmutable|null $effective_from
 * @property string|null $created_by
 * @property string|null $approved_by
 * @property CarbonImmutable|null $approved_at
 * @property string|null $approval_note
 * @property CarbonImmutable|null $published_at
 * @property CarbonImmutable|null $retired_at
 */
class LegalDocument extends Model
{
    use HasUuids;

    public const TYPES = [
        'terms_of_use' => 'Termos de Uso',
        'privacy_policy' => 'Política de Privacidade',
        'subscription_contract' => 'Contrato de Assinatura',
    ];

    protected $table = 'legal.documents';

    protected $fillable = ['type', 'version', 'title', 'body', 'effective_from'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'effective_from' => 'immutable_date',
            'approved_at' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
        ];
    }

    public static function hashBody(string $body): string
    {
        return hash('sha256', $body);
    }

    /** @param  Builder<LegalDocument>  $query */
    public function scopePublished(Builder $query): void
    {
        $query->where('status', 'published');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }
}
