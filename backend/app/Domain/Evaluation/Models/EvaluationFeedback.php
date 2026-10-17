<?php

namespace App\Domain\Evaluation\Models;

use App\Domain\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Avaliação do participante (evaluation.feedback): somente inclusão. Cada
 * envio é uma nova versão; as anteriores ficam como histórico e ninguém
 * (titular ou painel) as altera.
 *
 * @property string $id
 * @property string $grant_id
 * @property int $version
 */
class EvaluationFeedback extends Model
{
    use BelongsToTenant;

    public const FEATURES = ['yes', 'partial', 'no'];

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $table = 'evaluation.feedback';

    protected $fillable = ['grant_id', 'user_id', 'version', 'overall', 'ease', 'features', 'difficulties', 'suggestions', 'comment'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'overall' => 'integer',
            'ease' => 'integer',
            'created_at' => 'immutable_datetime',
        ];
    }
}
