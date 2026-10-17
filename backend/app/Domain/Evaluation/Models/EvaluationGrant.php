<?php

namespace App\Domain\Evaluation\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Concessão do Programa de Avaliação (evaluation.grants). Somente leitura
 * pelo titular (RLS do tenant); criação e revogação são das funções admin.*.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property int $days
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable|null $revoked_at
 */
class EvaluationGrant extends Model
{
    use BelongsToTenant;

    public const ACTIVE = 'active';

    public const PENDING = 'pending';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'evaluation.grants';

    protected function casts(): array
    {
        return [
            'days' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** Concessão mais recente do tenant corrente. */
    public static function current(): ?self
    {
        return self::query()->orderByDesc('created_at')->first();
    }

    public function status(CarbonImmutable $now): string
    {
        return match (true) {
            $this->revoked_at !== null => self::REVOKED,
            $now->lessThan($this->starts_at) => self::PENDING,
            $now->lessThan($this->ends_at) => self::ACTIVE,
            default => self::EXPIRED,
        };
    }

    public function isActive(CarbonImmutable $now): bool
    {
        return $this->status($now) === self::ACTIVE;
    }

    /** Fim do acesso: a data prevista ou a da revogação. */
    public function endedAt(): CarbonImmutable
    {
        return $this->revoked_at !== null && $this->revoked_at->lessThan($this->ends_at) ? $this->revoked_at : $this->ends_at;
    }

    /** Até quando a avaliação final pode ser enviada (janela curta após o fim). */
    public function feedbackUntil(): CarbonImmutable
    {
        return $this->endedAt()->addDays((int) config('n1rota.evaluation.feedback_grace_days'));
    }

    public function daysRemaining(CarbonImmutable $now): int
    {
        return $this->isActive($now) ? (int) ceil($now->diffInSeconds($this->ends_at) / 86400) : 0;
    }
}
