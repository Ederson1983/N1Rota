<?php

namespace App\Domain\Evaluation\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Concessão do Programa de Avaliação (evaluation.grants). Somente leitura
 * pelo titular (RLS do tenant); criação, alteração e revogação são das
 * funções admin.*.
 *
 * Dois tipos: avaliação (15 ou 30 dias, com avaliação do participante) e
 * licença gratuita (cortesia: 6 ou 12 meses ou sem prazo, ends_at nulo).
 * Ambos dão acesso completo enquanto em vigor (SubscriptionAccess).
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $user_id
 * @property string $kind
 * @property int|null $days
 * @property int|null $months
 * @property string|null $grant_reason
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $ends_at nulo = sem prazo determinado
 * @property CarbonImmutable|null $revoked_at
 */
class EvaluationGrant extends Model
{
    use BelongsToTenant;

    public const ACTIVE = 'active';

    public const PENDING = 'pending';

    public const EXPIRED = 'expired';

    public const REVOKED = 'revoked';

    public const KIND_EVALUATION = 'evaluation';

    public const KIND_COURTESY = 'courtesy';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'evaluation.grants';

    protected function casts(): array
    {
        return [
            'days' => 'integer',
            'months' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** Concessão mais recente do tenant corrente (qualquer tipo): define o acesso. */
    public static function current(): ?self
    {
        return self::latestQuery()->first();
    }

    /** Concessão mais recente do Programa de Avaliação (tela "Avaliar o N1Rota"). */
    public static function currentEvaluation(): ?self
    {
        return self::latestQuery()->where('kind', self::KIND_EVALUATION)->first();
    }

    /** Em uma mesma transação created_at pode empatar: a nova concessão sucede a revogada. */
    private static function latestQuery(): Builder
    {
        return self::query()->orderByDesc('created_at')
            ->orderByRaw('revoked_at is null desc')
            ->orderByDesc('starts_at')->orderByDesc('id');
    }

    public function isCourtesy(): bool
    {
        return $this->kind === self::KIND_COURTESY;
    }

    public function status(CarbonImmutable $now): string
    {
        return match (true) {
            $this->revoked_at !== null => self::REVOKED,
            $now->lessThan($this->starts_at) => self::PENDING,
            $this->ends_at === null || $now->lessThan($this->ends_at) => self::ACTIVE,
            default => self::EXPIRED,
        };
    }

    public function isActive(CarbonImmutable $now): bool
    {
        return $this->status($now) === self::ACTIVE;
    }

    /** Fim do acesso: a data prevista ou a da revogação. */
    public function endedAt(): ?CarbonImmutable
    {
        if ($this->revoked_at !== null && ($this->ends_at === null || $this->revoked_at->lessThan($this->ends_at))) {
            return $this->revoked_at;
        }

        return $this->ends_at;
    }

    /** Até quando a avaliação final pode ser enviada (janela curta após o fim). */
    public function feedbackUntil(): CarbonImmutable
    {
        return ($this->endedAt() ?? CarbonImmutable::now())->addDays((int) config('n1rota.evaluation.feedback_grace_days'));
    }

    public function daysRemaining(CarbonImmutable $now): int
    {
        return $this->isActive($now) && $this->ends_at !== null ? (int) ceil($now->diffInSeconds($this->ends_at) / 86400) : 0;
    }
}
