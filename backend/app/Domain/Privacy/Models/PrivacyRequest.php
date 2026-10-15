<?php

namespace App\Domain\Privacy\Models;

use App\Domain\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Registro de solicitação do titular (exportação ou exclusão). O token de
 * confirmação existe só no e-mail; aqui fica apenas o hash SHA-256.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $tenant_id
 * @property string $type
 * @property string $status
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $scheduled_for
 * @property CarbonImmutable|null $completed_at
 */
class PrivacyRequest extends Model
{
    use HasUuids;

    public const TYPE_EXPORT = 'export';

    public const TYPE_DELETION = 'deletion';

    /** Cópia legível dos dados (PDF) baixada pelo titular. */
    public const TYPE_ACCESS = 'access';

    public const PENDING = 'pending_confirmation';

    public const CONFIRMED = 'confirmed';

    public const COMPLETED = 'completed';

    public const EXPIRED = 'expired';

    protected $table = 'core.privacy_requests';

    protected $fillable = ['user_id', 'tenant_id', 'type', 'status', 'token_hash', 'expires_at', 'ip_address', 'note'];

    protected $attributes = [
        'tenant_id' => null,
        'token_hash' => null,
        'expires_at' => null,
        'confirmed_at' => null,
        'scheduled_for' => null,
        'completed_at' => null,
        'note' => null,
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'scheduled_for' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
